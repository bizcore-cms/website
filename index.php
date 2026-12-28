<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/onboarding.php';
require_once __DIR__ . '/lib/dashboard.php';
require_once __DIR__ . '/lib/email.php';
require_once __DIR__ . '/lib/workspace.php';
require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/apps.php';
require_once __DIR__ . '/lib/assistant.php';
require_once __DIR__ . '/lib/office_exports.php';
bizcore_start_session();

$currentUser = bizcore_current_user();
$currentView = (string) ($_GET['view'] ?? 'dashboard');
$showDashboard = $currentUser && in_array(
    $currentView,
    ['dashboard', 'calendar', 'notifications', 'documents', 'messages', 'storage', 'apps', 'appzone', 'team', 'billing', 'assistant'],
    true
);
$currentView = $showDashboard ? $currentView : 'dashboard';
$returnParameters = ['view' => $currentView];
foreach (['calendar', 'date', 'mode', 'type', 'id', 'app', 'drive', 'folder', 'tab', 'sort', 'q', 'conversation', 'category'] as $returnKey) {
    if (isset($_GET[$returnKey]) && is_scalar($_GET[$returnKey])) {
        $returnParameters[$returnKey] = (string) $_GET[$returnKey];
    }
}
$defaultReturnTo = 'index.php?' . http_build_query($returnParameters);
$userId = (int) ($currentUser['id'] ?? 0);
$dashboard = $showDashboard ? bizcore_dashboard_data($currentUser) : null;
$canAccessApps = $showDashboard && (int) $dashboard['workspace_id'] > 0
    && bizcore_workspace_feature_allowed($userId, (int) $dashboard['workspace_id'], 'apps');
$billingSnapshot = $showDashboard && (int) $dashboard['workspace_id'] > 0
    ? bizcore_billing_snapshot((int) $dashboard['workspace_id'])
    : null;
$flash = $_SESSION['bizcore_flash'] ?? null;
unset($_SESSION['bizcore_flash']);
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatSize = static function (int $bytes): string {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 1) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
};
$timezone = $showDashboard ? bizcore_calendar_timezone($userId) : 'UTC';
$timezoneObject = new DateTimeZone($timezone);
$today = (new DateTimeImmutable('now', $timezoneObject))->format('l, F j, Y');
$calendars = $showDashboard ? bizcore_calendar_list($userId) : [];
$selectedCalendarId = (int) ($_GET['calendar'] ?? 0);
$selectedCalendar = null;
foreach ($calendars as $calendar) {
    if ($selectedCalendarId === (int) $calendar['id']) {
        $selectedCalendar = $calendar;
        break;
    }
}
if ($selectedCalendar === null && $calendars !== []) {
    $selectedCalendar = $calendars[0];
    $selectedCalendarId = (int) $selectedCalendar['id'];
}
$calendarDate = (string) ($_GET['date'] ?? (new DateTimeImmutable('now', $timezoneObject))->format('Y-m-d'));
$parsedCalendarDate = DateTimeImmutable::createFromFormat('!Y-m-d', $calendarDate, $timezoneObject);
if (!$parsedCalendarDate || $parsedCalendarDate->format('Y-m-d') !== $calendarDate) {
    $parsedCalendarDate = new DateTimeImmutable('today', $timezoneObject);
    $calendarDate = $parsedCalendarDate->format('Y-m-d');
}
$calendarView = (string) ($_GET['mode'] ?? 'month');
if (!in_array($calendarView, ['month', 'week', 'day', 'agenda'], true)) {
    $calendarView = 'month';
}
$calendarStart = match ($calendarView) {
    'week' => $parsedCalendarDate->modify('-' . ((int) $parsedCalendarDate->format('N') - 1) . ' days')->setTime(0, 0),
    'day', 'agenda' => $parsedCalendarDate->setTime(0, 0),
    default => $parsedCalendarDate->modify('first day of this month')->modify('-' . ((int) $parsedCalendarDate->modify('first day of this month')->format('N') - 1) . ' days')->setTime(0, 0),
};
$calendarDays = match ($calendarView) {
    'day' => 1,
    'agenda' => 30,
    'week' => 7,
    default => 42,
};
$calendarEnd = $calendarStart->modify('+' . $calendarDays . ' days');
$calendarEvents = [];
if ($showDashboard && $currentView === 'calendar' && $selectedCalendarId > 0) {
    $calendarEvents = bizcore_calendar_events(
        $userId,
        $calendarStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        $calendarEnd->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        $selectedCalendarId
    );
}
$eventsByDay = [];
foreach ($calendarEvents as $calendarEvent) {
    $eventLocalStart = (new DateTimeImmutable($calendarEvent['occurrence_start_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
    $eventsByDay[$eventLocalStart->format('Y-m-d')][] = $calendarEvent;
}
$editEvent = $showDashboard && $currentView === 'calendar' && !empty($_GET['event'])
    ? bizcore_calendar_get_event($userId, (int) $_GET['event'])
    : null;
$editEventCanEdit = $editEvent !== null && bizcore_calendar_can_edit($userId, (int) $editEvent['calendar_id'])
    && ($editEvent['visibility'] !== 'private' || (int) $editEvent['created_by'] === $userId);
$calendarMembers = [];
if ($showDashboard && $currentView === 'calendar' && $selectedCalendar
    && $selectedCalendar['calendar_type'] === 'shared' && $dashboard['is_host']) {
    $memberStatement = bizcore_database()->prepare(
        'SELECT u.id, u.first_name, u.last_name, u.email, wm.role, cp.permission
         FROM workspace_members wm JOIN users u ON u.id = wm.user_id
         LEFT JOIN calendar_permissions cp ON cp.calendar_id = ? AND cp.user_id = u.id
         WHERE wm.workspace_id = ? AND wm.joined_at IS NOT NULL ORDER BY wm.role, u.first_name, u.last_name'
    );
    $memberStatement->execute([$selectedCalendarId, (int) $dashboard['workspace_id']]);
    $calendarMembers = $memberStatement->fetchAll();
}
$eventAttachments = [];
if ($editEvent) {
    $attachmentStatement = bizcore_database()->prepare(
        'SELECT id, original_name, size_bytes FROM event_attachments WHERE event_id = ? ORDER BY id'
    );
    $attachmentStatement->execute([(int) $editEvent['id']]);
    $eventAttachments = $attachmentStatement->fetchAll();
}
$notifications = $showDashboard ? bizcore_notifications_for_user($userId, 50) : [];
$unreadNotifications = $showDashboard ? bizcore_unread_notification_count($userId) : 0;
$notificationPreferences = [];
if ($showDashboard) {
    foreach (['calendar', 'workspace', 'billing', 'support'] as $category) {
        $notificationPreferences[$category] = bizcore_notification_preference($userId, $category);
    }
}
$document = null;
$documents = [];
$documentsError = null;
$documentType = 'document';
if ($showDashboard && $currentView === 'documents') {
    $documentType = (string) ($_GET['type'] ?? 'document');
    if (!in_array($documentType, ['document', 'spreadsheet', 'note'], true)) {
        $documentType = 'document';
    }
    try {
        $documents = bizcore_apps_documents($userId, $documentType, (string) ($_GET['q'] ?? ''));
    } catch (RuntimeException $exception) {
        $documentsError = $exception->getMessage();
    }
    $requestedDocumentId = (int) ($_GET['id'] ?? 0);
    if ($requestedDocumentId > 0) {
        try {
            $candidate = bizcore_apps_document($userId, $requestedDocumentId);
            if ($candidate['document_type'] === $documentType) {
                $document = $candidate;
            }
        } catch (RuntimeException) {
            $document = null;
        }
    }
}
$applicationCatalog = [];
$pendingApplicationRequests = [];
$marketplaceApplications = [];
$marketplaceFeatured = [];
$marketplaceListing = null;
$marketplaceError = null;
$marketplaceInstalled = [];
$teamData = null;
$billingPlans = [];
$billingAddons = [];
$billingPayments = [];
$billingSubscriptions = [];
$billingAppSubscriptions = [];
$assistantConversations = [];
$assistantMessages = [];
$assistantConversation = null;
$assistantUsage = null;
$assistantError = null;
$assistantConfigured = false;
if ($showDashboard && in_array($currentView, ['apps', 'assistant'], true)) {
    $applicationCatalog = bizcore_apps_catalog($userId);
}
if ($showDashboard && $currentView === 'apps' && $dashboard['is_host']) {
    $pendingApplicationRequests = bizcore_apps_pending_requests($userId);
}
if ($showDashboard && $currentView === 'appzone') {
    $marketplaceFeatured = bizcore_apps_marketplace_featured();
    if (isset($_GET['app']) && is_scalar($_GET['app']) && (string) $_GET['app'] !== '') {
        try {
            $marketplaceListing = bizcore_apps_marketplace_listing((string) $_GET['app']);
        } catch (RuntimeException $exception) {
            $marketplaceError = $exception->getMessage();
        }
    } else {
        $defaultMarketplaceSort = (string) ($_GET['category'] ?? '') === 'recent' ? 'newest' : 'popular';
        $marketplaceApplications = bizcore_apps_marketplace_catalog([
            'category' => (string) ($_GET['category'] ?? ''),
            'q' => (string) ($_GET['q'] ?? ''),
            'sort' => (string) ($_GET['sort'] ?? $defaultMarketplaceSort),
        ]);
    }
    $installedStatement = bizcore_database()->prepare(
        'SELECT application_id FROM application_installations WHERE workspace_id = ?'
    );
    $installedStatement->execute([(int) $dashboard['workspace_id']]);
    $marketplaceInstalled = array_fill_keys(array_map('intval', $installedStatement->fetchAll(PDO::FETCH_COLUMN)), true);
}
if ($showDashboard && $currentView === 'team' && $dashboard['is_host']) {
    $teamData = bizcore_workspace_team_data($userId);
}
if ($showDashboard && $currentView === 'billing') {
    $billingPlans = bizcore_billing_plans();
    $billingAddons = bizcore_billing_addons();
    $workspaceId = (int) $dashboard['workspace_id'];
    $paymentStatement = bizcore_database()->prepare(
        'SELECT amount_minor, currency, status, metadata, created_at
         FROM payments WHERE workspace_id = ? ORDER BY created_at DESC, id DESC LIMIT 50'
    );
    $paymentStatement->execute([$workspaceId]);
    $billingPayments = $paymentStatement->fetchAll();
    $subscriptionStatement = bizcore_database()->prepare(
        "SELECT s.id, s.status, s.current_period_end, s.cancel_at_period_end, p.name AS plan_name,
                (SELECT GROUP_CONCAT(si.item_key) FROM subscription_items si WHERE si.subscription_id = s.id) AS item_keys
         FROM subscriptions s JOIN plans p ON p.id = s.plan_id
         WHERE s.workspace_id = ? AND s.provider = 'stripe' AND s.status IN ('active', 'trialing', 'past_due')
         ORDER BY s.id DESC"
    );
    $subscriptionStatement->execute([$workspaceId]);
    $billingSubscriptions = $subscriptionStatement->fetchAll();
    $appSubscriptionStatement = bizcore_database()->prepare(
        'SELECT s.id, s.status, s.current_period_end, s.cancel_at_period_end, a.name AS application_name, a.price_minor
         FROM application_subscriptions s JOIN applications a ON a.id = s.application_id
         WHERE s.workspace_id = ? AND s.status IN ("active", "trialing", "past_due")
         ORDER BY a.name'
    );
    $appSubscriptionStatement->execute([$workspaceId]);
    $billingAppSubscriptions = $appSubscriptionStatement->fetchAll();
}
if ($showDashboard && $currentView === 'assistant') {
    $assistantConversations = bizcore_assistant_conversations($userId, (string) ($_GET['q'] ?? ''));
    $requestedConversationId = (int) ($_GET['conversation'] ?? 0);
    if ($requestedConversationId > 0) {
        try {
            $assistantConversation = bizcore_assistant_conversation($userId, $requestedConversationId);
            $assistantMessages = bizcore_assistant_messages($userId, $requestedConversationId);
        } catch (RuntimeException $exception) {
            $assistantError = $exception->getMessage();
        }
    }
    $assistantUsage = bizcore_assistant_usage_snapshot($userId);
    $assistantConfigured = bizcore_assistant_config()['configured'];
}
$workspaceMessages = [];
$workspaceMessagesError = null;
if ($showDashboard && $currentView === 'messages') {
    if (!bizcore_workspace_feature_allowed($userId, (int) $dashboard['workspace_id'], 'collaboration')) {
        $workspaceMessagesError = 'Your Host has disabled collaboration features for your workspace account.';
    } else {
        $messageStatement = bizcore_database()->prepare(
            'SELECT m.*, u.first_name, u.last_name FROM workspace_messages m
             JOIN users u ON u.id = m.sender_user_id WHERE m.workspace_id = ?
             ORDER BY m.created_at DESC, m.id DESC LIMIT 50'
        );
        $messageStatement->execute([(int) $dashboard['workspace_id']]);
        $workspaceMessages = $messageStatement->fetchAll();
    }
}
$workspaceFolders = [];
$storageDrives = $showDashboard ? bizcore_storage_drives($userId) : [];
$storageDrive = null;
$storageQuota = null;
$storageFiles = [];
$storageFolders = [];
$storageDeletedFolders = [];
$storageSharedFolders = [];
$storageSharedFolderPath = [];
$storageSharedFolderId = 0;
$storageAllFolders = [];
$storageBreadcrumbs = [];
$storageFolderId = null;
$storageView = 'drive';
$storageSort = 'updated';
$storageSearch = '';
$storageError = null;
if ($showDashboard && $currentView === 'storage') {
    try {
        $requestedDrive = (int) ($_GET['drive'] ?? 0);
        foreach ($storageDrives as $candidateDrive) {
            if ($requestedDrive === (int) $candidateDrive['id']) {
                $storageDrive = $candidateDrive;
                break;
            }
        }
        if ($storageDrive === null && $storageDrives !== []) {
            $storageDrive = $storageDrives[0];
        }
        $storageView = (string) ($_GET['tab'] ?? 'drive');
        if (!in_array($storageView, ['drive', 'recent', 'favorites', 'shared', 'trash', 'drives'], true)) {
            $storageView = 'drive';
        }
        $storageSort = (string) ($_GET['sort'] ?? 'updated');
        if (!in_array($storageSort, ['updated', 'name', 'size'], true)) {
            $storageSort = 'updated';
        }
        $storageSearch = trim((string) ($_GET['q'] ?? ''));
        if ($storageDrive !== null) {
            $storageDrive = bizcore_storage_drive($userId, (int) $storageDrive['id']);
            $storageQuota = bizcore_storage_quota_snapshot((int) $storageDrive['workspace_id']);
            $requestedFolder = (int) ($_GET['folder'] ?? 0);
            if ($requestedFolder > 0) {
                $requestedFolderData = bizcore_storage_folder($userId, $requestedFolder);
                if ((int) $requestedFolderData['drive_id'] === (int) $storageDrive['id']) {
                    $storageFolderId = $requestedFolder;
                    $breadcrumbFolder = $requestedFolderData;
                    while ($breadcrumbFolder) {
                        array_unshift($storageBreadcrumbs, $breadcrumbFolder);
                        $parentId = (int) ($breadcrumbFolder['parent_folder_id'] ?? 0);
                        $breadcrumbFolder = $parentId > 0 ? bizcore_storage_folder($userId, $parentId) : null;
                    }
                }
            }
            if ($storageView !== 'drives') {
                if ($storageView === 'shared' && (int) ($_GET['shared_folder'] ?? 0) > 0) {
                    $storageSharedFolderId = (int) $_GET['shared_folder'];
                    $storageSharedFolderPath = bizcore_storage_shared_folder_path($userId, $storageSharedFolderId);
                    $sharedContents = bizcore_storage_shared_folder_contents($userId, $storageSharedFolderId);
                    $storageFiles = $sharedContents['files'];
                    $storageFolders = $sharedContents['folders'];
                } else {
                    $storageFiles = bizcore_storage_list_files(
                        $userId,
                        (int) $storageDrive['id'],
                        $storageFolderId,
                        $storageView,
                        $storageSearch,
                        $storageSort
                    );
                    $storageFolders = $storageView === 'drive'
                        ? bizcore_storage_list_folders($userId, (int) $storageDrive['id'], $storageFolderId)
                        : [];
                }
                $storageDeletedFolders = $storageView === 'trash'
                    ? bizcore_storage_list_deleted_folders($userId, (int) $storageDrive['id'])
                    : [];
                $storageSharedFolders = $storageView === 'shared' && $storageSharedFolderPath === []
                    ? bizcore_storage_shared_folders($userId)
                    : [];
                $storageAllFolders = bizcore_storage_all_folders($userId, (int) $storageDrive['id']);
                $favoriteStatement = bizcore_database()->prepare('SELECT file_id FROM storage_favorites WHERE user_id = ?');
                $favoriteStatement->execute([$userId]);
                $favoriteIds = array_fill_keys(array_map('intval', $favoriteStatement->fetchAll(PDO::FETCH_COLUMN)), true);
                foreach ($storageFiles as &$storageFile) {
                    $fullStorageFile = bizcore_storage_file((int) $storageFile['id']);
                    $storageFile['permission'] = $fullStorageFile
                        ? (bizcore_storage_permission_for_file($userId, $fullStorageFile) ?? '')
                        : '';
                    $storageFile['is_favorite'] = isset($favoriteIds[(int) $storageFile['id']]);
                }
                unset($storageFile);
            }
        }
    } catch (RuntimeException $exception) {
        $storageError = $exception->getMessage();
    }
}
$workspaces = $showDashboard ? bizcore_user_workspaces($userId) : [];
$userAppearance = '';
if ($showDashboard && (int) ($currentUser['id'] ?? 0) > 0) {
    $appearanceStatement = bizcore_database()->prepare('SELECT appearance FROM user_preferences WHERE user_id = ?');
    $appearanceStatement->execute([(int) $currentUser['id']]);
    $savedAppearance = $appearanceStatement->fetchColumn();
    if (in_array($savedAppearance, ['light', 'dark', 'system'], true)) {
        $userAppearance = $savedAppearance;
    }
}
$onboardingProfile = $showDashboard && (int) ($currentUser['id'] ?? 0) > 0
    ? bizcore_onboarding_profile((int) $currentUser['id'])
    : null;
$profileImageAvailable = !empty($onboardingProfile['profile_image_filename']);
$profileAvatarContent = $profileImageAvailable
    ? '<img src="account.php?action=profile-image" alt="" loading="lazy">'
    : ($currentUser
        ? htmlspecialchars(strtoupper(substr($currentUser['first_name'], 0, 1) . substr($currentUser['last_name'], 0, 1)), ENT_QUOTES, 'UTF-8')
        : 'BC');
if ($showDashboard && (int) ($currentUser['id'] ?? 0) > 0 && !bizcore_onboarding_is_complete($currentUser)) {
    header('Location: account.php?action=onboarding');
    exit;
}
if ($showDashboard) {
    bizcore_process_due_calendar_reminders();
}

if (($_GET['action'] ?? '') === 'verify-email') {
    header('Location: account.php?' . $_SERVER['QUERY_STRING']);
    exit;
}
if (($_GET['action'] ?? '') === 'logout') {
    header('Location: account.php?action=logout');
    exit;
}

?>
<?php if (!$showDashboard): ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#080d18">
    <meta name="description" content="Manage your business, collaborate with your team, and get more done with BIZCORE.">
    <title>BIZCORE — Your Business, Powered by AI</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261228-foundation">
</head>
<body class="landing-page">
    <div class="landing-glow landing-glow-one" aria-hidden="true"></div>
    <div class="landing-glow landing-glow-two" aria-hidden="true"></div>
    <header class="landing-header">
        <a class="landing-brand" href="./" aria-label="BIZCORE home"><span>BIZ</span><strong>CORE</strong></a>
        <nav class="landing-nav" aria-label="Main navigation">
            <a href="#faq">FAQ</a>
            <a href="#plans">Plans</a>
            <?php if ($currentUser): ?>
                <a class="landing-login" href="?view=dashboard">Dashboard</a>
                <a class="landing-button landing-button-small" href="?view=dashboard">Open Dashboard</a>
            <?php else: ?>
                <a class="landing-login" href="account.php?action=login">Login</a>
                <a class="landing-button landing-button-small" href="account.php?action=register">Get Started FREE</a>
            <?php endif; ?>
        </nav>
    </header>

    <main class="landing-main">
        <section class="landing-hero">
            <div class="landing-hero-copy">
                <div class="landing-eyebrow"><span></span> THE BUSINESS WORKSPACE, REIMAGINED</div>
                <h1>Your Business.<br><span>Powered by AI.</span></h1>
                <p>A powerful, all-in-one platform to manage your business, collaborate with your team, and get more done — faster.</p>
                <div class="landing-actions">
                    <a class="landing-button" href="<?= $currentUser ? '?view=dashboard' : 'account.php?action=register' ?>"><?= $currentUser ? 'Open Dashboard' : 'Get Started FREE' ?> <span aria-hidden="true">→</span></a>
                    <a class="landing-secondary-link" href="#workspace">Learn More <span aria-hidden="true">↓</span></a>
                </div>
            </div>

            <section class="workspace-showcase" id="workspace" aria-label="BIZCORE workspace preview">
                <div class="showcase-light" aria-hidden="true"></div>
                <div class="laptop">
                    <div class="laptop-screen">
                        <div class="dashboard-preview">
                        <aside class="preview-sidebar">
                            <a class="preview-brand" href="./"><span>BIZ</span><strong>CORE</strong></a>
                            <span class="preview-label">WORKSPACE</span>
                            <span class="preview-nav-item preview-nav-active"><i>▦</i> Overview</span>
                            <span class="preview-nav-item"><i>✦</i> Assistant</span>
                            <span class="preview-nav-item"><i>▣</i> Calendar</span>
                            <span class="preview-nav-item"><i>◈</i> Messenger</span>
                            <span class="preview-nav-item"><i>▤</i> Storage</span>
                            <div class="preview-sidebar-user"><span>JD</span><strong>Jordan Davis<small>My workspace</small></strong></div>
                        </aside>
                        <div class="preview-content">
                            <div class="preview-topbar"><span>Workspace <b>/</b> Overview</span><span class="preview-topbar-right">⌕　 Search　　◉　 <i>JD</i></span></div>
                            <div class="preview-welcome"><div><span>MONDAY, JUNE 16</span><h2>Good morning, Jordan <em>✦</em></h2><p>Everything you need, all in one place.</p></div><span class="preview-date">☼　Today</span></div>
                            <div class="preview-metrics">
                                <div><span>Storage used</span><strong>2.4 <small>GB</small></strong><i class="meter"><b></b></i></div>
                                <div><span>Team members</span><strong>08</strong><small class="metric-foot">Your growing team</small></div>
                                <div><span>Upcoming events</span><strong>04</strong><small class="metric-foot">Next 7 days</small></div>
                            </div>
                            <div class="preview-lower">
                                <section class="preview-apps">
                                    <div class="preview-section-heading"><strong>Your apps</strong><span>View all ↗</span></div>
                                    <div class="preview-app-grid">
                                        <div><i class="app-assistant">✦</i><span>Assistant</span></div>
                                        <div><i class="app-messenger">◉</i><span>Messenger</span></div>
                                        <div><i class="app-calendar">▣</i><span>Calendar</span></div>
                                        <div><i class="app-storage">▤</i><span>Storage</span></div>
                                        <div><i class="app-wordbase">W</i><span>WordBase</span></div>
                                        <div><i class="app-spreadsheets">▦</i><span>Spreadsheets</span></div>
                                        <div><i class="app-appzone">◈</i><span>AppZone</span></div>
                                        <div><i class="app-notes">▧</i><span>Notes</span></div>
                                        <div><i class="app-contacts">♧</i><span>Contacts</span></div>
                                    </div>
                                </section>
                                <section class="preview-activity">
                                    <div class="preview-section-heading"><strong>Recent activity</strong><span>•••</span></div>
                                    <div class="activity-entry"><i class="activity-calendar">▣</i><span><strong>Lunch with Jim</strong><small>Calendar event</small></span><time>12:30 PM</time></div>
                                    <div class="activity-entry"><i class="activity-notes">▧</i><span><strong>Shopping list added</strong><small>Notes</small></span><time>10:12 AM</time></div>
                                    <div class="activity-entry"><i class="activity-music">♫</i><span><strong>Music File Added</strong><small>Always.mp3</small></span><time>Yesterday</time></div>
                                    <div class="activity-entry"><i class="activity-folder">▰</i><span><strong>New Folder Created</strong><small>Projects</small></span><time>Yesterday</time></div>
                                </section>
                            </div>
                        </div>
                        </div>
                    </div>
                    <div class="laptop-base"><span></span></div>
                </div>
                <div class="showcase-caption"><span class="caption-pulse"></span> YOUR WHOLE WORKDAY. ONE WORKSPACE.</div>
            </section>
        </section>

        <section class="landing-features" aria-label="BIZCORE features">
            <span>Secure Cloud Storage</span><i>✦</i>
            <span>Smart Calendar &amp; Reminders</span><i>✦</i>
            <span>Team Collaboration</span><i>✦</i>
            <span>Powerful Apps &amp; Extensions</span><i>✦</i>
            <span>Built-in AI Assistant</span>
        </section>

        <section class="landing-bottom" id="plans">
            <div>
                <span class="landing-eyebrow">ONE PLACE TO MAKE IT HAPPEN</span>
                <h2>Make room for what’s next.</h2>
                <p>Bring your tools, team, and ideas together in BIZCORE.</p>
            </div>
            <a class="landing-button" href="<?= $currentUser ? '?view=dashboard' : 'account.php?action=register' ?>"><?= $currentUser ? 'Open Dashboard' : 'Get Started FREE' ?> <span aria-hidden="true">→</span></a>
        </section>

        <section class="landing-faq" id="faq">
            <div><span class="landing-eyebrow">GOOD TO KNOW</span><h2>Frequently asked questions</h2></div>
            <div class="faq-list">
                <details><summary>What is BIZCORE?</summary><p>BIZCORE is an all-in-one business workspace for managing work, collaborating with your team, and getting help from built-in AI.</p></details>
                <details><summary>What can I do in my workspace?</summary><p>Bring together your calendar, messages, files, notes, contacts, documents, spreadsheets, and more in one place.</p></details>
                <details><summary>How do I get started?</summary><p>Create your account to get started with BIZCORE.</p></details>
            </div>
        </section>
    </main>

    <footer class="landing-footer">
        <a class="landing-brand" href="./" aria-label="BIZCORE home"><span>BIZ</span><strong>CORE</strong></a>
        <div class="landing-footer-meta">
            <span>© 2027 BizcoreCMS.com, All Rights Reserved</span>
            <nav class="landing-footer-links" aria-label="Legal">
                <a href="account.php?page=privacy">Privacy</a>
                <a href="account.php?page=terms">Terms</a>
            </nav>
        </div>
    </footer>
</body>
</html>
<?php exit; endif; ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f4f6fa">
    <meta name="description" content="A preview of the BIZCORE business workspace dashboard.">
    <title><?= $h(match ($currentView) { 'apps' => 'Apps', 'assistant' => 'BIZCORE Assistant', 'calendar' => 'Calendar', 'documents' => 'Workspace Apps', default => 'Dashboard' }) ?> — BIZCORE</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261228-foundation">
    <script src="assets/js/spreadsheet-formulas.js?v=20270112-apps" defer></script>
    <script src="assets/js/spreadsheet.js?v=20270112-apps" defer></script>
    <script src="assets/js/apps.js?v=20270112-apps" defer></script>
    <script src="assets/js/app.js?v=20261228-foundation" defer></script>
</head>
<body data-user-appearance="<?= htmlspecialchars($userAppearance, ENT_QUOTES, 'UTF-8') ?>" data-save-appearance="<?= $showDashboard && (int) ($currentUser['id'] ?? 0) > 0 ? 'true' : 'false' ?>" data-csrf-token="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <svg class="icon-library" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
        <symbol id="i-grid" viewBox="0 0 24 24"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></symbol>
        <symbol id="i-spark" viewBox="0 0 24 24"><path d="m12 3 1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3Z"/><path d="m19 15 .9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9L19 15Z"/></symbol>
        <symbol id="i-calendar" viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="16" rx="2.5"/><path d="M7.5 3v4M16.5 3v4M3.5 10h17"/></symbol>
        <symbol id="i-apps" viewBox="0 0 24 24"><rect x="3.5" y="3.5" width="7" height="7" rx="2"/><rect x="13.5" y="3.5" width="7" height="7" rx="2"/><rect x="3.5" y="13.5" width="7" height="7" rx="2"/><rect x="13.5" y="13.5" width="7" height="7" rx="2"/></symbol>
        <symbol id="i-store" viewBox="0 0 24 24"><path d="M4 10v10.5h16V10M3 9l2-5h14l2 5"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0M9 20.5v-6h6v6"/></symbol>
        <symbol id="i-folder" viewBox="0 0 24 24"><path d="M3 6.5A2.5 2.5 0 0 1 5.5 4H10l2 2h6.5A2.5 2.5 0 0 1 21 8.5v9a2.5 2.5 0 0 1-2.5 2.5h-13A2.5 2.5 0 0 1 3 17.5v-11Z"/><path d="M3.5 9h17"/></symbol>
        <symbol id="i-circle-help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.6 9a2.5 2.5 0 1 1 4.1 1.9c-1.1.9-1.7 1.2-1.7 2.6M12 17h.01"/></symbol>
        <symbol id="i-message" viewBox="0 0 24 24"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2v-8.5A7.5 7.5 0 1 1 20 11.5Z"/><path d="M8 11h8M8 14.5h5"/></symbol>
        <symbol id="i-search" viewBox="0 0 24 24"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.5 4.5"/></symbol>
        <symbol id="i-bell" viewBox="0 0 24 24"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4"/></symbol>
        <symbol id="i-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
        <symbol id="i-chevron" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></symbol>
        <symbol id="i-chevron-down" viewBox="0 0 24 24"><path d="m7 10 5 5 5-5"/></symbol>
        <symbol id="i-arrow-up-right" viewBox="0 0 24 24"><path d="M7 17 17 7M7 7h10v10"/></symbol>
        <symbol id="i-more" viewBox="0 0 24 24"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></symbol>
        <symbol id="i-file" viewBox="0 0 24 24"><path d="M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10Z"/><path d="M13 3v7h7M8 14h8M8 17.5h6"/></symbol>
        <symbol id="i-sheet" viewBox="0 0 24 24"><path d="M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10Z"/><path d="M13 3v7h7M8 14h8M8 17.5h8M11 13.5v4"/></symbol>
        <symbol id="i-image" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2.5"/><circle cx="8.5" cy="9" r="1.5"/><path d="m21 15-5-5L5 20"/></symbol>
        <symbol id="i-slides" viewBox="0 0 24 24"><rect x="3.5" y="4" width="17" height="13" rx="2"/><path d="M12 17v4M8 21h8M8 8h8M8 11h5"/></symbol>
        <symbol id="i-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
        <symbol id="i-map-pin" viewBox="0 0 24 24"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></symbol>
        <symbol id="i-users" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M10 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM20 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/></symbol>
        <symbol id="i-credit-card" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/></symbol>
        <symbol id="i-check" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></symbol>
        <symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
        <symbol id="i-close" viewBox="0 0 24 24"><path d="m18 6-12 12M6 6l12 12"/></symbol>
        <symbol id="i-chat" viewBox="0 0 24 24"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2v-8.5A7.5 7.5 0 1 1 20 11.5Z"/></symbol>
    </svg>

    <div class="app-shell">
        <div class="sidebar-scrim" data-close-menu></div>
        <aside class="sidebar" id="sidebar" aria-label="Main navigation">
            <a class="brand" href="#" aria-label="BIZCORE home">
                <span class="brand-word"><span class="brand-full">BIZ<span>CORE</span></span><span class="brand-mark" aria-hidden="true">B</span></span>
            </a>

            <div class="nav-caption">WORKSPACE</div>
            <nav class="main-nav">
                <a class="nav-item <?= $currentView === 'dashboard' ? 'is-active' : '' ?>" href="?view=dashboard" <?= $currentView === 'dashboard' ? 'aria-current="page"' : '' ?>><svg class="icon"><use href="#i-grid"/></svg><span>Dashboard</span></a>
                <a class="nav-item <?= $currentView === 'assistant' ? 'is-active' : '' ?>" href="?view=assistant" <?= $currentView === 'assistant' ? 'aria-current="page"' : '' ?>><svg class="icon assistant-nav-icon"><use href="#i-spark"/></svg><span>Assistant</span><span class="nav-new">AI</span></a>
                <a class="nav-item <?= $currentView === 'calendar' ? 'is-active' : '' ?>" href="?view=calendar" <?= $currentView === 'calendar' ? 'aria-current="page"' : '' ?>><svg class="icon"><use href="#i-calendar"/></svg><span>Calendar</span></a>
                <a class="nav-item <?= $currentView === 'apps' ? 'is-active' : '' ?>" href="?view=apps" <?= $currentView === 'apps' ? 'aria-current="page"' : '' ?>><svg class="icon"><use href="#i-apps"/></svg><span>Apps</span></a>
                <a class="nav-item <?= $currentView === 'appzone' ? 'is-active' : '' ?>" href="?view=appzone" <?= $currentView === 'appzone' ? 'aria-current="page"' : '' ?>><svg class="icon"><use href="#i-store"/></svg><span>AppZone</span></a>
                <a class="nav-item <?= $currentView === 'storage' ? 'is-active' : '' ?>" href="?view=storage" <?= $currentView === 'storage' ? 'aria-current="page"' : '' ?>><svg class="icon"><use href="#i-folder"/></svg><span>Storage</span></a>
            </nav>

            <a class="upgrade-card" href="?view=billing">
                <span class="upgrade-orb">✦</span>
                <span><strong>Make room to grow</strong><small>Explore BIZCORE plans</small></span>
                <svg class="icon"><use href="#i-arrow-up-right"/></svg>
            </a>
            <?php if ($currentUser && $dashboard['is_host']): ?>
                <nav class="sidebar-management-nav" aria-label="Workspace management">
                    <a class="nav-item <?= $currentView === 'team' ? 'is-active' : '' ?>" href="?view=team"><svg class="icon"><use href="#i-users"/></svg><span>Team Management</span></a>
                    <a class="nav-item <?= $currentView === 'billing' ? 'is-active' : '' ?>" href="?view=billing"><svg class="icon"><use href="#i-credit-card"/></svg><span>Membership &amp; Billing</span></a>
                </nav>
            <?php endif; ?>

            <div class="sidebar-bottom">
                <div class="nav-caption">SUPPORT</div>
                <button class="nav-item" type="button" data-action="help"><svg class="icon"><use href="#i-circle-help"/></svg><span>Help center</span></button>
                <button class="nav-item" type="button" data-action="support"><svg class="icon"><use href="#i-message"/></svg><span>Contact support</span></button>
                <div class="sidebar-profile">
                    <span class="profile-avatar"><?= $profileAvatarContent ?></span>
                    <span class="profile-name"><strong><?= $currentUser ? htmlspecialchars(trim($currentUser['first_name'] . ' ' . $currentUser['last_name']), ENT_QUOTES, 'UTF-8') : 'Guest preview' ?></strong><small><?= $currentUser ? htmlspecialchars(ucwords(str_replace('_', ' ', $currentUser['primary_role'])), ENT_QUOTES, 'UTF-8') : 'No account connected' ?></small></span>
                    <button class="icon-button profile-menu" type="button" aria-label="Profile options" data-action="profile"><svg class="icon"><use href="#i-more"/></svg></button>
                </div>
                <?php if ($currentUser): ?>
                    <a class="sidebar-sign-out" href="account.php?action=logout">Sign out</a>
                <?php endif; ?>
            </div>
        </aside>

        <aside class="assistant-drawer" id="assistant-drawer" aria-label="Assistant projects" hidden>
            <div class="assistant-drawer-heading">
                <div><span class="assistant-drawer-kicker">BIZCORE</span><h2>Assistant</h2></div>
                <button class="icon-button assistant-close" type="button" aria-label="Close Assistant projects" data-close-assistant><svg class="icon"><use href="#i-close"/></svg></button>
            </div>
            <button class="new-project-button" type="button" data-action="new-project"><svg class="icon"><use href="#i-plus"/></svg><span>New Project</span><kbd>⌘ N</kbd></button>
            <div class="project-divider"></div>
            <div class="project-list-heading"><span>YOUR PROJECTS</span></div>
            <nav class="project-list" aria-label="Your projects">
                <?php foreach (($dashboard['projects'] ?? []) as $project): ?>
                    <a class="project-item" href="?view=dashboard#projects">
                        <span class="project-name"><svg class="icon"><use href="#i-chat"/></svg><strong><?= $h($project['name']) ?></strong></span>
                        <span class="project-tokens"><span>Created <?= $h(date('M j', strtotime($project['created_at']))) ?></span></span>
                    </a>
                <?php endforeach; ?>
                <?php if (empty($dashboard['projects'])): ?>
                    <p class="project-empty">You have no projects yet.</p>
                <?php endif; ?>
            </nav>
            <p class="assistant-plan-note">Projects in this list are saved in your workspace.</p>
        </aside>

        <main class="main-content">
            <header class="topbar">
                <button class="icon-button menu-button" type="button" aria-label="Open navigation menu" aria-expanded="false" aria-controls="sidebar" data-open-menu><svg class="icon"><use href="#i-menu"/></svg></button>
                <div class="breadcrumbs"><span>BIZCORE</span><svg class="icon"><use href="#i-chevron"/></svg><strong><?= $h(match ($currentView) { 'calendar' => 'Calendar', 'notifications' => 'Notifications', 'documents' => 'Documents', 'messages' => 'Messages', 'storage' => 'Storage', 'apps' => 'Apps', 'assistant' => 'BIZCORE Assistant', default => 'Dashboard' }) ?></strong></div>
                <?php if (count($workspaces) > 1): ?>
                    <form method="post" action="api.php" class="workspace-switcher">
                        <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="workspace-switch">
                        <label class="sr-only" for="active-workspace">Active workspace</label><select id="active-workspace" name="workspace_id" onchange="this.form.submit()">
                            <?php foreach ($workspaces as $workspace): ?><option value="<?= (int) $workspace['id'] ?>" <?= (int) $workspace['id'] === (int) $dashboard['workspace_id'] ? 'selected' : '' ?>><?= $h($workspace['name']) ?></option><?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
                <div class="topbar-actions">
                    <label class="search-box">
                        <svg class="icon"><use href="#i-search"/></svg>
                        <input id="file-search" type="search" placeholder="Search files..." autocomplete="off" aria-label="Search recent files">
                        <kbd>⌘ K</kbd>
                    </label>
                    <div class="topbar-divider"></div>
                    <div class="appearance-control">
                        <span class="appearance-label">Appearance</span>
                        <select id="appearance" aria-label="Color appearance">
                            <option value="light">Light</option>
                            <option value="dark">Dark</option>
                            <option value="system">System</option>
                        </select>
                    </div>
                    <div class="notification-wrap">
                        <button class="icon-button notification-button" type="button" aria-label="Notifications" aria-expanded="false" data-notifications>
                            <svg class="icon"><use href="#i-bell"/></svg><?php if ($unreadNotifications > 0): ?><span class="notification-dot"></span><?php endif; ?>
                        </button>
                        <div class="notification-popover" id="notification-popover" hidden>
                            <div class="notification-popover-heading"><strong>Notifications</strong><span><?= $unreadNotifications ?> unread</span></div>
                            <?php if ($notifications === []): ?>
                                <p>You have no notifications yet.</p>
                            <?php else: ?>
                                <?php foreach (array_slice($notifications, 0, 5) as $notification): ?>
                                    <?php $notificationPayload = json_decode((string) ($notification['payload'] ?? ''), true); ?>
                                    <div class="notification-preview <?= empty($notification['read_at']) ? 'is-unread' : '' ?>">
                                        <strong><?= $h($notification['title']) ?></strong>
                                        <p><?= $h($notification['body']) ?></p>
                                        <small><?= $h(date('M j, g:i A', strtotime($notification['created_at'] . ' UTC'))) ?></small>
                                        <?php if (empty($notification['read_at'])): ?>
                                            <form method="post" action="api.php">
                                                <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>">
                                                <input type="hidden" name="action" value="notification-read">
                                                <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
                                                <input type="hidden" name="return_to" value="index.php?view=notifications">
                                                <button class="notification-read-button" type="submit">Mark read</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (is_array($notificationPayload) && !empty($notificationPayload['url'])): ?>
                                            <a href="<?= $h((string) $notificationPayload['url']) ?>">Open</a>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <a class="notification-all-link" href="?view=notifications">View notification history</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <button class="top-profile" type="button" data-action="profile" aria-label="<?= $currentUser ? htmlspecialchars(trim($currentUser['first_name'] . ' ' . $currentUser['last_name']) . ' profile', ENT_QUOTES, 'UTF-8') : 'Guest preview profile' ?>">
                        <span class="profile-avatar"><?= $profileAvatarContent ?></span><svg class="icon"><use href="#i-chevron-down"/></svg>
                    </button>
                </div>
            </header>

            <div class="page-content">
                <?php if (is_array($flash)): ?>
                    <div class="flash-message flash-<?= $h((string) ($flash['kind'] ?? 'success')) ?>" role="status"><?= $h((string) ($flash['message'] ?? '')) ?></div>
                <?php endif; ?>
                <?php if ($emailWarning = bizcore_resend_configuration_warning()): ?>
                    <div class="flash-message flash-warning" role="status"><?= $h($emailWarning) ?></div>
                <?php endif; ?>
                <?php if ($currentView === 'dashboard'): ?>
                    <div class="preview-notice"><span class="notice-dot"></span><strong>BIZCORE ID: <?= $h((string) $currentUser['username']) ?></strong><span>Account: <?= $h((string) ($onboardingProfile['company_name'] ?? 'BIZCORE')) ?>. Workspace data is isolated by account.</span></div>

                <section class="welcome-row">
                    <div>
                        <p class="eyebrow"><?= $h($today) ?></p>
                        <h1>Welcome back, <?= $h((string) $currentUser['first_name']) ?> <span class="wave">✦</span></h1>
                        <p class="welcome-subtitle">Here’s what’s happening across your workspace.</p>
                    </div>
                    <div class="new-menu-wrap">
                        <button class="button button-primary" type="button" data-action="create" aria-expanded="false" aria-controls="new-menu"><svg class="icon"><use href="#i-plus"/></svg><span>New</span><svg class="icon button-caret"><use href="#i-chevron-down"/></svg></button>
                        <div class="new-menu" id="new-menu" hidden>
                            <?php foreach (['project' => 'New Project', 'file' => 'New File', 'folder' => 'New Folder', 'message' => 'New Message', 'event' => 'New Calendar Event', 'note' => 'New Note', 'spreadsheet' => 'New Spreadsheet', 'document' => 'New Document'] as $type => $label): ?>
                                <button type="button" data-new-type="<?= $h($type) ?>"><?= $h($label) ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <section class="stats-grid <?= $dashboard['is_host'] ? 'is-host' : '' ?>" aria-label="Workspace overview">
                    <article class="stat-card">
                        <div class="stat-heading"><span>Storage used</span><span class="stat-icon storage-icon"><svg class="icon"><use href="#i-folder"/></svg></span></div>
                        <div class="stat-value"><?= $h($formatSize((int) $dashboard['storage_bytes'])) ?></div>
                        <div class="stat-foot stat-caption"><span>Recorded file storage</span><a class="stat-link" href="?view=storage">View storage <svg class="icon"><use href="#i-chevron"/></svg></a></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Total files</span><span class="stat-icon files-icon"><svg class="icon"><use href="#i-file"/></svg></span></div>
                        <div class="stat-value"><?= (int) $dashboard['file_count'] ?></div>
                        <div class="stat-foot stat-caption"><span>Across your workspace</span></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Upcoming events</span><span class="stat-icon events-icon"><svg class="icon"><use href="#i-calendar"/></svg></span></div>
                        <div class="stat-value"><?= (int) $dashboard['event_count'] ?></div>
                        <div class="stat-foot stat-caption"><span>Next 7 days</span><a class="stat-link" href="?view=calendar">View calendar <svg class="icon"><use href="#i-chevron"/></svg></a></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Installed apps</span><span class="stat-icon apps-icon"><svg class="icon"><use href="#i-apps"/></svg></span></div>
                        <div class="stat-value"><?= (int) $dashboard['app_count'] ?></div>
                        <div class="stat-foot stat-caption"><span>Ready in your workspace</span></div>
                    </article>
                    <?php if ($dashboard['is_host']): ?>
                        <article class="stat-card host-stat">
                            <div class="stat-heading"><span>Team members</span><span class="stat-icon apps-icon"><svg class="icon"><use href="#i-users"/></svg></span></div>
                            <div class="stat-value"><?= (int) $dashboard['team_count'] ?></div>
                            <div class="stat-foot stat-caption"><span>Active team accounts</span></div>
                        </article>
                    <?php endif; ?>
                </section>

                <section class="quick-access-section">
                    <div class="section-heading">
                        <div><h2>Quick access</h2><p>Pick up where you left off</p></div>
                        <a class="text-button" href="?view=apps">View all apps <svg class="icon"><use href="#i-chevron"/></svg></a>
                    </div>
                    <div class="quick-access-grid">
                        <a class="quick-app" href="?view=documents&type=document">
                            <span class="app-icon wordbase">W</span><span class="quick-app-copy"><strong>Wordbase</strong><small>Documents</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </a>
                        <a class="quick-app" href="?view=documents&type=spreadsheet">
                            <span class="app-icon spreadsheets"><svg class="icon"><use href="#i-sheet"/></svg></span><span class="quick-app-copy"><strong>Spreadsheets</strong><small>Data &amp; analysis</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </a>
                        <a class="quick-app" href="?view=documents&type=note">
                            <span class="app-icon notes"><svg class="icon"><use href="#i-file"/></svg></span><span class="quick-app-copy"><strong>Notes</strong><small>Ideas &amp; lists</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </a>
                        <a class="quick-app assistant-app" href="?view=assistant">
                            <span class="app-icon assistant"><svg class="icon"><use href="#i-spark"/></svg></span><span class="quick-app-copy"><strong>Assistant</strong><small>AI workspace helper</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </a>
                    </div>
                </section>

                <section class="promo-banner">
                    <div class="promo-art" aria-hidden="true"><span class="promo-orbit orbit-one"></span><span class="promo-orbit orbit-two"></span><span class="promo-spark">✦</span><span class="promo-dot"></span></div>
                    <div class="promo-copy">
                        <span class="promo-kicker"><?= $dashboard['is_host'] ? 'DISCOVER APPZONE' : 'GROW WITH BIZCORE' ?></span>
                        <h2><?= $dashboard['is_host'] ? 'A better way to work starts here.' : 'Make room for what’s next.' ?></h2>
                        <p><?= $dashboard['is_host'] ? 'Find thoughtful tools to make your team’s day a little easier.' : 'Explore workspace plans and tools as your business grows.' ?></p>
                    </div>
                    <?php if ($dashboard['is_host']): ?>
                        <a class="button button-light" href="?view=appzone">Explore apps <svg class="icon"><use href="#i-arrow-up-right"/></svg></a>
                    <?php else: ?>
                        <a class="button button-light" href="?view=billing">Explore plans <svg class="icon"><use href="#i-arrow-up-right"/></svg></a>
                    <?php endif; ?>
                </section>

                <div class="dashboard-columns">
                    <section class="panel recent-panel">
                        <div class="panel-heading"><div><h2>Recent files</h2><p>Your latest workspace activity</p></div><button class="text-button" type="button" data-section="Storage">View all <svg class="icon"><use href="#i-chevron"/></svg></button></div>
                        <div class="file-table-wrap">
                            <table class="file-table">
                                <thead><tr><th>Name</th><th>Modified</th><th>Size</th><th><span class="sr-only">Actions</span></th></tr></thead>
                                <tbody id="file-list">
                                    <?php foreach ($dashboard['files'] as $file): ?>
                                        <?php
                                            $extension = strtoupper(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                                            $typeClass = str_contains(strtolower((string) $file['mime_type']), 'spreadsheet') ? 'sheet-type' : (str_contains(strtolower((string) $file['mime_type']), 'image') ? 'image-type' : 'doc-type');
                                            $modified = (new DateTimeImmutable($file['updated_at'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
                                        ?>
                                        <tr data-searchable="<?= $h(strtolower($file['name'] . ' ' . $extension)) ?>">
                                            <td><span class="file-cell"><span class="file-type <?= $typeClass ?>"><svg class="icon"><use href="#i-file"/></svg></span><span><strong><?= $h($file['name']) ?></strong><small><?= $h($extension ?: 'File') ?></small></span></span></td>
                                            <td><?= $h($modified->format('M j, g:i A')) ?></td>
                                            <td><?= $h($formatSize((int) $file['size_bytes'])) ?></td>
                                            <td><a class="icon-button row-more" aria-label="Open <?= $h($file['name']) ?>" href="<?= !empty($file['storage_path']) ? 'api.php?action=file-download&id=' . (int) $file['id'] : '?view=storage&file=' . (int) $file['id'] ?>"><svg class="icon"><use href="#i-arrow-up-right"/></svg></a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if ($dashboard['files'] === []): ?>
                                        <tr><td colspan="4" class="empty-state-cell">No files in this workspace yet. Use New to create your first item.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                            <p class="empty-search" id="empty-search" hidden>No matching files.</p>
                        </div>
                    </section>

                    <section class="panel events-panel">
                        <div class="panel-heading"><div><h2>Upcoming events</h2><p>Next seven days</p></div><a class="icon-button calendar-shortcut" href="?view=calendar" aria-label="Open calendar"><svg class="icon"><use href="#i-calendar"/></svg></a></div>
                        <div class="event-list">
                            <?php foreach ($dashboard['events'] as $event): ?>
                                <?php
                                    $eventStartLocal = (new DateTimeImmutable($event['occurrence_start_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
                                    $eventEndLocal = (new DateTimeImmutable($event['occurrence_end_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
                                    $eventColor = preg_match('/^#[a-fA-F0-9]{6}$/', (string) $event['color']) ? $event['color'] : '#397CC5';
                                ?>
                                <a class="event-item event-item-link" href="?view=calendar&calendar=<?= (int) $event['calendar_id'] ?>&event=<?= (int) $event['id'] ?>&date=<?= $h($eventStartLocal->format('Y-m-d')) ?>">
                                    <div class="event-date"><span><?= $h(strtoupper($eventStartLocal->format('M'))) ?></span><strong><?= $h($eventStartLocal->format('j')) ?></strong></div>
                                    <div class="event-details"><strong><?= $h($event['title']) ?></strong>
                                        <span><svg class="icon"><use href="#i-clock"/></svg> <?= !empty($event['all_day']) ? 'All day' : $h($eventStartLocal->format('g:i A') . ' – ' . $eventEndLocal->format('g:i A')) ?></span>
                                        <?php if (!empty($event['location']) || !empty($event['meeting_url'])): ?><span><svg class="icon"><use href="#i-map-pin"/></svg> <?= $h((string) ($event['location'] ?: $event['meeting_url'])) ?></span><?php endif; ?>
                                    </div><span class="event-marker" style="background:<?= $h($eventColor) ?>"></span>
                                </a>
                            <?php endforeach; ?>
                            <?php if ($dashboard['events'] === []): ?><p class="empty-state">No upcoming events.</p><?php endif; ?>
                        </div>
                        <a class="events-footer" href="?view=calendar">Open calendar <svg class="icon"><use href="#i-arrow-up-right"/></svg></a>
                    </section>
                </div>
                <?php if ($dashboard['is_host']): ?>
                    <section class="host-overview" id="projects">
                        <div class="section-heading"><div><h2>Workspace overview</h2><p>Team activity and pending requests</p></div></div>
                        <div class="host-overview-grid">
                            <article class="panel"><h3>Pending application requests</h3><p class="host-count"><?= (int) $dashboard['pending_requests'] ?></p><p>Requests waiting for workspace review.</p></article>
                            <article class="panel"><h3>Team activity</h3>
                                <?php if ($dashboard['activity'] === []): ?><p>No team activity recorded yet.</p><?php else: ?>
                                    <ul class="activity-list">
                                        <?php foreach ($dashboard['activity'] as $activity): ?>
                                            <li><strong><?= $h(trim(($activity['first_name'] ?? '') . ' ' . ($activity['last_name'] ?? '')) ?: 'Workspace member') ?></strong> <?= $h(str_replace(['.', '_'], ' ', $activity['action'])) ?><small><?= $h(date('M j, g:i A', strtotime($activity['created_at'] . ' UTC'))) ?></small></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </article>
                            <article class="panel"><h3>Invite a team member</h3><p>Invite a person by email. They join as a Team Member.</p>
                                <form method="post" action="api.php" class="invite-form">
                                    <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="team-invite"><input type="hidden" name="return_to" value="index.php?view=dashboard">
                                    <label class="sr-only" for="team-invite-email">Team member email</label><input id="team-invite-email" type="email" name="email" placeholder="name@example.com" required>
                                    <button class="button button-outline" type="submit">Send invitation</button>
                                </form>
                            </article>
                        </div>
                    </section>
                <?php endif; ?>
                <?php elseif ($currentView === 'calendar'): ?>
                    <?php
                        $canEditCalendar = $selectedCalendar && bizcore_calendar_can_edit($userId, $selectedCalendarId);
                        $canShareCalendars = $dashboard['is_host']
                            && bizcore_user_has_permission($userId, 'calendar.share', (int) $dashboard['workspace_id']);
                        $calendarTitle = match ($calendarView) {
                            'week' => $calendarStart->format('M j') . ' – ' . $calendarEnd->modify('-1 day')->format('M j, Y'),
                            'day' => $parsedCalendarDate->format('l, F j, Y'),
                            'agenda' => $parsedCalendarDate->format('M j') . ' – ' . $calendarEnd->modify('-1 day')->format('M j, Y'),
                            default => $parsedCalendarDate->format('F Y'),
                        };
                        $calendarStep = match ($calendarView) { 'week' => '-7 days', 'day' => '-1 day', 'agenda' => '-30 days', default => '-1 month' };
                        $calendarNextStep = match ($calendarView) { 'week' => '+7 days', 'day' => '+1 day', 'agenda' => '+30 days', default => '+1 month' };
                        $calendarBase = '?view=calendar&calendar=' . $selectedCalendarId . '&mode=' . rawurlencode($calendarView) . '&date=';
                        $calendarReturnTo = 'index.php?view=calendar&calendar=' . $selectedCalendarId . '&mode=' . rawurlencode($calendarView) . '&date=' . rawurlencode($calendarDate);
                    ?>
                    <section class="calendar-page">
                        <div class="calendar-heading">
                            <div><p class="eyebrow">YOUR WORKSPACE CALENDAR</p><h1>Calendar</h1><p class="welcome-subtitle">Create events and coordinate your schedule.</p></div>
                            <?php if ($canEditCalendar): ?><button class="button button-primary" type="button" data-open-event><svg class="icon"><use href="#i-plus"/></svg>New event</button><?php endif; ?>
                        </div>
                        <div class="panel calendar-toolbar">
                            <form method="get" class="calendar-picker">
                                <input type="hidden" name="view" value="calendar">
                                <input type="hidden" name="mode" value="<?= $h($calendarView) ?>">
                                <input type="hidden" name="date" value="<?= $h($calendarDate) ?>">
                                <label for="calendar-select">Calendar</label>
                                <select id="calendar-select" name="calendar" onchange="this.form.submit()">
                                    <?php foreach ($calendars as $calendar): ?>
                                        <option value="<?= (int) $calendar['id'] ?>" <?= (int) $calendar['id'] === $selectedCalendarId ? 'selected' : '' ?>><?= $h($calendar['name']) ?><?= $calendar['calendar_type'] === 'shared' ? ' · Shared' : ' · Personal' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                            <div class="calendar-date-controls">
                                <a class="button button-outline" href="<?= $calendarBase . $h($parsedCalendarDate->modify($calendarStep)->format('Y-m-d')) ?>" aria-label="Previous period">‹</a>
                                <a class="button button-outline" href="<?= $calendarBase . $h((new DateTimeImmutable('today', $timezoneObject))->format('Y-m-d')) ?>">Today</a>
                                <a class="button button-outline" href="<?= $calendarBase . $h($parsedCalendarDate->modify($calendarNextStep)->format('Y-m-d')) ?>" aria-label="Next period">›</a>
                                <h2><?= $h($calendarTitle) ?></h2>
                            </div>
                            <nav class="calendar-view-switch" aria-label="Calendar view">
                                <?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'agenda' => 'Agenda'] as $mode => $label): ?>
                                    <a class="<?= $calendarView === $mode ? 'is-selected' : '' ?>" href="?view=calendar&calendar=<?= $selectedCalendarId ?>&mode=<?= $h($mode) ?>&date=<?= $h($calendarDate) ?>"><?= $h($label) ?></a>
                                <?php endforeach; ?>
                            </nav>
                        </div>

                        <?php if (!$selectedCalendar): ?>
                            <div class="panel empty-state">No calendars are available for this account yet.</div>
                        <?php elseif ($calendarView === 'month'): ?>
                            <section class="panel month-calendar" aria-label="Monthly calendar">
                                <div class="month-weekdays"><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday): ?><span><?= $weekday ?></span><?php endforeach; ?></div>
                                <div class="month-grid">
                                    <?php for ($dayIndex = 0; $dayIndex < 42; $dayIndex++): ?>
                                        <?php $day = $calendarStart->modify('+' . $dayIndex . ' days'); $dayKey = $day->format('Y-m-d'); ?>
                                        <div class="month-day <?= $day->format('m') !== $parsedCalendarDate->format('m') ? 'is-outside-month' : '' ?> <?= $dayKey === (new DateTimeImmutable('today', $timezoneObject))->format('Y-m-d') ? 'is-today' : '' ?>">
                                            <span class="month-day-number"><?= $h($day->format('j')) ?></span>
                                            <?php foreach (array_slice($eventsByDay[$dayKey] ?? [], 0, 3) as $event): ?>
                                                <?php $color = preg_match('/^#[a-fA-F0-9]{6}$/', (string) $event['color']) ? $event['color'] : '#397CC5'; ?>
                                                <a class="calendar-event-chip" style="--event-color:<?= $h($color) ?>" href="?view=calendar&calendar=<?= (int) $event['calendar_id'] ?>&mode=month&date=<?= $h($dayKey) ?>&event=<?= (int) $event['id'] ?>"><?= $h($event['title']) ?></a>
                                            <?php endforeach; ?>
                                            <?php if (count($eventsByDay[$dayKey] ?? []) > 3): ?><span class="more-events">+<?= count($eventsByDay[$dayKey]) - 3 ?> more</span><?php endif; ?>
                                        </div>
                                    <?php endfor; ?>
                                </div>
                            </section>
                        <?php else: ?>
                            <section class="panel agenda-calendar" aria-label="<?= $h(ucfirst($calendarView)) ?> calendar">
                                <?php for ($dayIndex = 0; $dayIndex < $calendarDays; $dayIndex++): ?>
                                    <?php $day = $calendarStart->modify('+' . $dayIndex . ' days'); $dayKey = $day->format('Y-m-d'); ?>
                                    <div class="agenda-day">
                                        <h3><?= $h($day->format('D, M j')) ?></h3>
                                        <?php if (empty($eventsByDay[$dayKey])): ?><p class="empty-day">No events</p><?php else: ?>
                                            <?php foreach ($eventsByDay[$dayKey] as $event): ?>
                                                <?php
                                                    $eventStartLocal = (new DateTimeImmutable($event['occurrence_start_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
                                                    $eventEndLocal = (new DateTimeImmutable($event['occurrence_end_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject);
                                                    $color = preg_match('/^#[a-fA-F0-9]{6}$/', (string) $event['color']) ? $event['color'] : '#397CC5';
                                                ?>
                                                <a class="agenda-event" style="--event-color:<?= $h($color) ?>" href="?view=calendar&calendar=<?= (int) $event['calendar_id'] ?>&mode=<?= $h($calendarView) ?>&date=<?= $h($dayKey) ?>&event=<?= (int) $event['id'] ?>">
                                                    <strong><?= $h($event['title']) ?></strong>
                                                    <span><?= !empty($event['all_day']) ? 'All day' : $h($eventStartLocal->format('g:i A') . ' – ' . $eventEndLocal->format('g:i A')) ?></span>
                                                    <?php if ($event['location'] || $event['meeting_url']): ?><small><?= $h((string) ($event['location'] ?: $event['meeting_url'])) ?></small><?php endif; ?>
                                                </a>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endfor; ?>
                            </section>
                        <?php endif; ?>

                        <?php if ($editEvent): ?>
                            <?php
                                $eventStartLocal = (new DateTimeImmutable($editEvent['starts_at_utc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($editEvent['time_zone']));
                                $eventEndLocal = (new DateTimeImmutable($editEvent['ends_at_utc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($editEvent['time_zone']));
                            ?>
                            <section class="panel event-detail">
                                <div class="panel-heading"><div><h2><?= $h($editEvent['title']) ?></h2><p><?= $h($eventStartLocal->format('D, M j, Y') . (!empty($editEvent['all_day']) ? ' · All day' : ' · ' . $eventStartLocal->format('g:i A') . ' – ' . $eventEndLocal->format('g:i A'))) ?> (<?= $h($editEvent['time_zone']) ?>)</p></div>
                                    <?php if ($editEventCanEdit): ?><button class="button button-outline" type="button" data-open-event data-edit-event="<?= (int) $editEvent['id'] ?>">Edit event</button><?php endif; ?>
                                </div>
                                <?php if ($editEvent['description']): ?><p><?= nl2br($h($editEvent['description'])) ?></p><?php endif; ?>
                                <?php if ($editEvent['location']): ?><p><strong>Location:</strong> <?= $h($editEvent['location']) ?></p><?php endif; ?>
                                <?php if ($editEvent['meeting_url']): ?><p><strong>Meeting link:</strong> <a href="<?= $h($editEvent['meeting_url']) ?>" rel="noopener noreferrer"><?= $h($editEvent['meeting_url']) ?></a></p><?php endif; ?>
                                <?php if ($eventAttachments !== []): ?><div class="attachment-list"><strong>Attachments</strong><?php foreach ($eventAttachments as $attachment): ?><a href="api.php?action=attachment-download&id=<?= (int) $attachment['id'] ?>"><?= $h($attachment['original_name']) ?> <small><?= $h($formatSize((int) $attachment['size_bytes'])) ?></small></a><?php endforeach; ?></div><?php endif; ?>
                                <?php if ($editEventCanEdit): ?><form method="post" action="api.php" class="inline-delete-form" onsubmit="return confirm('Delete this event and its recurring series?')"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="event-delete"><input type="hidden" name="event_id" value="<?= (int) $editEvent['id'] ?>"><input type="hidden" name="return_to" value="<?= $h($calendarReturnTo) ?>"><button class="text-danger" type="submit">Delete event</button></form><?php endif; ?>
                            </section>
                        <?php elseif (!empty($_GET['event'])): ?>
                            <p class="flash-message flash-warning">This event is unavailable or you do not have permission to view its details.</p>
                        <?php endif; ?>

                        <?php if ($canShareCalendars): ?>
                            <section class="panel calendar-sharing">
                                <h2>Shared team calendars</h2>
                                <form method="post" action="api.php" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="shared-calendar-create">
                                    <label>Calendar name <input name="name" maxlength="120" required></label>
                                    <label>Member access <select name="member_permission"><option value="view">View events</option><option value="edit">View and edit events</option></select></label>
                                    <button class="button button-primary" type="submit">Create shared calendar</button>
                                </form>
                                <?php if ($calendarMembers !== []): ?>
                                    <h3>Members of <?= $h($selectedCalendar['name']) ?></h3>
                                    <?php foreach ($calendarMembers as $member): ?>
                                        <?php if ((int) $member['id'] === (int) $selectedCalendar['owner_user_id']) { continue; } ?>
                                        <form method="post" action="api.php" class="permission-row">
                                            <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="calendar-member-permission">
                                            <input type="hidden" name="calendar_id" value="<?= $selectedCalendarId ?>"><input type="hidden" name="member_id" value="<?= (int) $member['id'] ?>"><input type="hidden" name="return_to" value="<?= $h($calendarReturnTo) ?>">
                                            <span><?= $h(trim($member['first_name'] . ' ' . $member['last_name'])) ?> <small><?= $h($member['email']) ?></small></span>
                                            <select name="permission"><option value="none" <?= !$member['permission'] ? 'selected' : '' ?>>No access</option><option value="view" <?= $member['permission'] === 'view' ? 'selected' : '' ?>>View</option><option value="edit" <?= $member['permission'] === 'edit' ? 'selected' : '' ?>>Edit</option></select>
                                            <button class="button button-outline" type="submit">Save</button>
                                        </form>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </section>
                        <?php endif; ?>
                        <form method="post" action="api.php" class="timezone-form">
                            <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="timezone"><input type="hidden" name="return_to" value="<?= $h($calendarReturnTo) ?>">
                            <label for="calendar-timezone">Display timezone</label><select id="calendar-timezone" name="time_zone"><?php foreach (DateTimeZone::listIdentifiers() as $timezoneOption): ?><option value="<?= $h($timezoneOption) ?>" <?= $timezoneOption === $timezone ? 'selected' : '' ?>><?= $h($timezoneOption) ?></option><?php endforeach; ?></select>
                            <button class="text-button" type="submit">Save timezone</button>
                        </form>
                    </section>

                    <?php if ($canEditCalendar): ?>
                        <?php
                            $formEventCalendar = $editEventCanEdit ? (int) $editEvent['calendar_id'] : $selectedCalendarId;
                            $eventFormStart = $editEventCanEdit
                                ? (new DateTimeImmutable($editEvent['starts_at_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject)->format('Y-m-d\TH:i')
                                : $parsedCalendarDate->setTime(10, 0)->format('Y-m-d\TH:i');
                            $eventFormEnd = $editEventCanEdit
                                ? (new DateTimeImmutable($editEvent['ends_at_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject)->format('Y-m-d\TH:i')
                                : $parsedCalendarDate->setTime(10, 30)->format('Y-m-d\TH:i');
                            $eventFormErrorReturnTo = $editEventCanEdit
                                ? $calendarReturnTo . '&event=' . (int) $editEvent['id']
                                : $calendarReturnTo . '&new_event=1';
                        ?>
                        <dialog class="app-dialog event-dialog" id="event-dialog" <?= $editEventCanEdit ? 'data-edit-event="' . (int) $editEvent['id'] . '"' : '' ?>>
                            <form method="post" action="api.php" enctype="multipart/form-data">
                                <div class="dialog-heading"><div><p class="eyebrow"><?= $editEventCanEdit ? 'UPDATE YOUR SCHEDULE' : 'ADD TO YOUR SCHEDULE' ?></p><h2><?= $editEventCanEdit ? 'Edit event' : 'New calendar event' ?></h2></div><button class="icon-button" type="button" data-close-dialog aria-label="Close"><svg class="icon"><use href="#i-close"/></svg></button></div>
                                <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="event-save"><input type="hidden" name="event_id" value="<?= $editEventCanEdit ? (int) $editEvent['id'] : 0 ?>"><input type="hidden" name="return_to" value="<?= $h($calendarReturnTo) ?>"><input type="hidden" name="error_return_to" value="<?= $h($eventFormErrorReturnTo) ?>">
                                <label>Event name <input name="title" maxlength="180" required value="<?= $editEventCanEdit ? $h($editEvent['title']) : '' ?>"></label>
                                <label>Calendar <select name="calendar_id"><?php foreach ($calendars as $calendar): if (!in_array($calendar['permission'], ['edit', 'manage'], true)) { continue; } ?><option value="<?= (int) $calendar['id'] ?>" <?= (int) $calendar['id'] === $formEventCalendar ? 'selected' : '' ?>><?= $h($calendar['name']) ?></option><?php endforeach; ?></select></label>
                                <div class="dialog-field-grid"><label>Starts<input name="starts_at" type="datetime-local" required value="<?= $h($eventFormStart) ?>"></label><label>Ends<input name="ends_at" type="datetime-local" required value="<?= $h($eventFormEnd) ?>"></label></div>
                                <label class="checkbox-label"><input type="checkbox" name="all_day" value="1" <?= $editEventCanEdit && !empty($editEvent['all_day']) ? 'checked' : '' ?>> All-day event</label>
                                <div class="dialog-field-grid"><label>Location<input name="location" maxlength="255" value="<?= $editEventCanEdit ? $h((string) $editEvent['location']) : '' ?>"></label><label>Meeting link<input name="meeting_url" type="url" placeholder="https://" value="<?= $editEventCanEdit ? $h((string) $editEvent['meeting_url']) : '' ?>"></label></div>
                                <label>Description<textarea name="description" rows="3" maxlength="10000"><?= $editEventCanEdit ? $h((string) $editEvent['description']) : '' ?></textarea></label>
                                <label>Attendee emails <input name="attendees" placeholder="name@example.com, colleague@example.com" value="<?= $editEventCanEdit ? $h((string) $editEvent['attendee_emails']) : '' ?>"><small>Separate addresses with commas. Up to 20 invitees.</small></label>
                                <div class="dialog-field-grid"><label>Repeat<select name="recurrence_rule"><option value="none">Does not repeat</option><?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $rule => $label): ?><option value="<?= $h($rule) ?>" <?= $editEventCanEdit && $editEvent['recurrence_rule'] === $rule ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?></select></label><label>Repeat until<input name="recurrence_until" type="date" value="<?= $editEventCanEdit && $editEvent['recurrence_until_utc'] ? $h((new DateTimeImmutable($editEvent['recurrence_until_utc'], new DateTimeZone('UTC')))->setTimezone($timezoneObject)->format('Y-m-d')) : $h($calendarDate) ?>"></label></div>
                                <div class="dialog-field-grid"><label>Reminder<select name="reminder_minutes"><option value="0">No reminder</option><?php foreach ([5 => '5 minutes', 10 => '10 minutes', 15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 1440 => '1 day'] as $minutes => $label): ?><option value="<?= $minutes ?>" <?= $editEventCanEdit && (int) $editEvent['reminder_minutes'] === $minutes ? 'selected' : '' ?>><?= $h($label) ?> before</option><?php endforeach; ?></select></label><label>Color<input name="color" type="color" value="<?= $editEventCanEdit ? $h($editEvent['color']) : '#397CC5' ?>"></label></div>
                                <label>Visibility<select name="visibility"><option value="default" <?= !$editEventCanEdit || $editEvent['visibility'] === 'default' ? 'selected' : '' ?>>Calendar default</option><option value="private" <?= $editEventCanEdit && $editEvent['visibility'] === 'private' ? 'selected' : '' ?>>Private</option></select></label>
                                <label>Attachment (PDF, image, text, DOCX or XLSX; max 10 MB)<input type="file" name="attachment" accept=".pdf,.txt,.jpg,.jpeg,.png,.webp,.docx,.xlsx"></label>
                                <div class="dialog-actions"><button class="button button-outline" type="button" data-close-dialog>Cancel</button><button class="button button-primary" type="submit">Save event</button></div>
                            </form>
                        </dialog>
                    <?php endif; ?>
                <?php elseif ($currentView === 'notifications'): ?>
                    <section class="calendar-heading"><div><p class="eyebrow">YOUR WORKSPACE</p><h1>Notifications</h1><p class="welcome-subtitle">Invitations, reminders, and workspace updates.</p></div>
                        <?php if ($unreadNotifications > 0): ?><form method="post" action="api.php"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="notifications-read-all"><input type="hidden" name="return_to" value="index.php?view=notifications"><button class="button button-outline" type="submit">Mark all as read</button></form><?php endif; ?>
                    </section>
                    <section class="panel notification-history">
                        <?php if ($notifications === []): ?><p class="empty-state">No notifications yet. Calendar invitations and workspace updates will appear here.</p><?php else: ?>
                            <?php foreach ($notifications as $notification): ?>
                                <?php $payload = json_decode((string) ($notification['payload'] ?? ''), true); ?>
                                <article class="notification-row <?= empty($notification['read_at']) ? 'is-unread' : '' ?>">
                                    <div><span class="notification-category"><?= $h(ucfirst($notification['notification_key'])) ?></span><h2><?= $h($notification['title']) ?></h2><p><?= $h($notification['body']) ?></p><small><?= $h(date('M j, Y g:i A', strtotime($notification['created_at'] . ' UTC'))) ?> UTC</small></div>
                                    <div class="notification-row-actions">
                                        <?php if (is_array($payload) && !empty($payload['url'])): ?><a class="button button-outline" href="<?= $h((string) $payload['url']) ?>">Open</a><?php endif; ?>
                                        <?php if (empty($notification['read_at'])): ?><form method="post" action="api.php"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="notification-read"><input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>"><input type="hidden" name="return_to" value="index.php?view=notifications"><button class="text-button" type="submit">Mark read</button></form><?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>
                    <section class="panel notification-preferences">
                        <h2>Notification preferences</h2><p>Choose which categories appear in-app and which can be sent by email.</p>
                        <form method="post" action="api.php"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="notification-preferences">
                            <div class="preference-table"><span>Category</span><span>In-app</span><span>Email</span>
                                <?php foreach (['calendar' => 'Calendar invitations and reminders', 'workspace' => 'Workspace updates', 'billing' => 'Billing notifications', 'support' => 'Support replies'] as $category => $label): ?>
                                    <strong><?= $h($label) ?></strong>
                                    <label><span class="sr-only">In-app <?= $h($label) ?></span><input type="checkbox" name="in_app[<?= $h($category) ?>]" value="1" <?= $notificationPreferences[$category]['in_app_enabled'] ? 'checked' : '' ?>></label>
                                    <label><span class="sr-only">Email <?= $h($label) ?></span><input type="checkbox" name="email[<?= $h($category) ?>]" value="1" <?= $notificationPreferences[$category]['email_enabled'] ? 'checked' : '' ?>></label>
                                <?php endforeach; ?>
                            </div>
                            <button class="button button-primary" type="submit">Save preferences</button>
                        </form>
                    </section>
                <?php elseif ($currentView === 'documents'): ?>
                    <?php if ($documentsError): ?>
                        <section class="panel access-denied"><h1><?= $h(match ($documentType) { 'spreadsheet' => 'Spreadsheets', 'note' => 'Notes', default => 'Wordbase' }) ?></h1><p><?= $h($documentsError) ?></p></section>
                    <?php else: ?>
                    <section class="apps-page-heading">
                        <div><p class="eyebrow">WORKSPACE APPS</p><h1><?= $h(match ($documentType) { 'spreadsheet' => 'Spreadsheets', 'note' => 'Notes', default => 'Wordbase' }) ?></h1><p class="welcome-subtitle">Your private, autosaved workspace items.</p></div>
                        <button class="button button-primary" type="button" data-app-document-new="<?= $h($documentType) ?>">New <?= $h(match ($documentType) { 'spreadsheet' => 'spreadsheet', 'note' => 'note', default => 'document' }) ?></button>
                    </section>
                    <div class="apps-documents-layout">
                        <aside class="panel app-document-list">
                            <form method="get" class="app-search-form">
                                <input type="hidden" name="view" value="documents"><input type="hidden" name="type" value="<?= $h($documentType) ?>">
                                <label class="sr-only" for="document-search">Search <?= $h($documentType) ?>s</label>
                                <input id="document-search" type="search" name="q" value="<?= $h((string) ($_GET['q'] ?? '')) ?>" placeholder="Search <?= $h($documentType) ?>s">
                            </form>
                            <?php foreach ($documents as $listedDocument): ?>
                                <a class="app-document-row <?= $document && (int) $document['id'] === (int) $listedDocument['id'] ? 'is-selected' : '' ?>" href="?view=documents&type=<?= $h($documentType) ?>&id=<?= (int) $listedDocument['id'] ?>">
                                    <span><strong><?= !empty($listedDocument['is_favorite']) ? '★ ' : '' ?><?= $h($listedDocument['title']) ?></strong><small><?= !empty($listedDocument['category']) ? $h($listedDocument['category']) . ' · ' : '' ?>Updated <?= $h(date('M j, Y', strtotime($listedDocument['updated_at'] . ' UTC'))) ?></small></span>
                                </a>
                            <?php endforeach; ?>
                            <?php if ($documents === []): ?><p class="empty-state">No <?= $h($documentType) ?> items yet. Create one to get started.</p><?php endif; ?>
                        </aside>
                        <?php if ($document && $documentType === 'spreadsheet'): ?>
                            <?php
                                $workbook = json_decode((string) $document['content'], true);
                                if (!is_array($workbook) || !isset($workbook['sheets'])) {
                                    $workbook = ['sheets' => [['name' => 'Sheet1', 'cells' => [], 'styles' => []]]];
                                }
                            ?>
                            <section class="panel document-editor spreadsheet-app" id="spreadsheet-app" data-document-id="<?= (int) $document['id'] ?>">
                                <div class="editor-title-row"><label>Spreadsheet name<input name="title" maxlength="180" value="<?= $h($document['title']) ?>"></label><span data-save-status role="status">Saved</span></div>
                                <script type="application/json" id="spreadsheet-data"><?= json_encode($workbook, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
                                <div class="spreadsheet-toolbar" aria-label="Spreadsheet tools">
                                    <button type="button" data-sheet-add>Add sheet</button><button type="button" data-sheet-bold><strong>B</strong></button><button type="button" data-sheet-italic><em>I</em></button>
                                    <button type="button" data-sheet-sort>Sort rows</button><label>Filter <input type="search" data-sheet-filter placeholder="Filter rows"></label>
                                    <span class="toolbar-spacer"></span><button type="button" data-sheet-csv>Export CSV</button><button type="button" data-sheet-xlsx>Export XLSX</button>
                                    <button type="button" data-save-document-storage data-document-id="<?= (int) $document['id'] ?>">Save copy to Storage</button>
                                </div>
                                <div class="spreadsheet-scroll"><table class="spreadsheet-grid" data-sheet-grid aria-label="Editable spreadsheet grid"></table></div>
                                <nav class="spreadsheet-tabs" data-sheet-tabs aria-label="Workbook sheets"></nav>
                            </section>
                        <?php elseif ($document && $documentType === 'document'): ?>
                            <section class="panel document-editor wordbase-app" data-rich-document data-document-id="<?= (int) $document['id'] ?>">
                                <div class="editor-title-row"><label>Document name<input name="title" maxlength="180" value="<?= $h($document['title']) ?>"></label><span data-save-status role="status">Saved</span></div>
                                <div class="rich-text-toolbar" role="toolbar" aria-label="Wordbase formatting">
                                    <button type="button" data-rich-command="formatBlock" data-rich-value="p">Paragraph</button><button type="button" data-rich-command="formatBlock" data-rich-value="h1">Heading 1</button><button type="button" data-rich-command="formatBlock" data-rich-value="h2">Heading 2</button>
                                    <button type="button" data-rich-command="bold" aria-label="Bold"><strong>B</strong></button><button type="button" data-rich-command="italic" aria-label="Italic"><em>I</em></button><button type="button" data-rich-command="insertUnorderedList" aria-label="Bulleted list">• List</button><button type="button" data-rich-command="insertOrderedList" aria-label="Numbered list">1. List</button>
                                    <button type="button" data-rich-insert="table">Insert table</button><button type="button" data-rich-image>Insert image</button>
                                    <span class="toolbar-spacer"></span><a href="api.php?action=document-export&id=<?= (int) $document['id'] ?>&format=docx">Export DOCX</a><button type="button" data-export-pdf>Export PDF</button><button type="button" data-save-document-storage data-document-id="<?= (int) $document['id'] ?>">Save copy to Storage</button>
                                </div>
                                <input type="file" accept="image/png,image/jpeg,image/gif,image/webp" data-rich-image-input hidden>
                                <div class="rich-text-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Document content" data-document-content><?= $document['content_format'] === 'html' ? bizcore_apps_sanitize_html((string) $document['content']) : nl2br($h((string) $document['content'])) ?></div>
                                <p class="editor-hint">Changes save automatically. PDF export opens your browser’s print dialog.</p>
                            </section>
                        <?php elseif ($document): ?>
                            <section class="panel document-editor notes-app" data-rich-document data-note-document data-document-id="<?= (int) $document['id'] ?>">
                                <div class="editor-title-row"><label>Note title<input name="title" maxlength="180" value="<?= $h($document['title']) ?>"></label><span data-save-status role="status">Saved</span></div>
                                <label class="note-category-field">Category<input name="category" maxlength="100" value="<?= $h((string) ($document['category'] ?? '')) ?>" placeholder="e.g. Operations"></label>
                                <div class="rich-text-toolbar" role="toolbar" aria-label="Note formatting"><button type="button" data-rich-command="bold"><strong>B</strong></button><button type="button" data-rich-command="italic"><em>I</em></button><button type="button" data-rich-command="insertUnorderedList">• List</button><button type="button" data-rich-command="formatBlock" data-rich-value="h2">Heading</button>
                                    <label class="favorite-toggle"><input type="checkbox" name="favorite" <?= !empty($document['is_favorite']) ? 'checked' : '' ?>> Favorite</label>
                                    <span class="toolbar-spacer"></span><a href="api.php?action=document-export&id=<?= (int) $document['id'] ?>&format=txt">Export TXT</a><button type="button" data-save-document-storage data-document-id="<?= (int) $document['id'] ?>">Save copy to Storage</button>
                                </div>
                                <div class="rich-text-editor note-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Note content" data-document-content><?= $document['content_format'] === 'html' ? bizcore_apps_sanitize_html((string) $document['content']) : nl2br($h((string) $document['content'])) ?></div>
                                <div class="editor-hint"><span>Autosaved to your workspace</span><button type="button" class="text-danger" data-document-delete="<?= (int) $document['id'] ?>">Delete note</button></div>
                            </section>
                        <?php else: ?>
                            <section class="panel document-editor empty-state">Choose an item or create a new one.</section>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                <?php elseif ($currentView === 'appzone' && !$canAccessApps): ?>
                    <section class="panel access-denied"><h1>AppZone access unavailable</h1><p>Your Host has disabled applications for this workspace account.</p></section>
                <?php elseif ($currentView === 'appzone'): ?>
                    <?php if ($marketplaceListing): ?>
                        <?php
                            $listingPrice = (int) $marketplaceListing['price_minor'];
                            $listingInstalled = isset($marketplaceInstalled[(int) $marketplaceListing['id']]);
                            $listingIcon = (string) ($marketplaceListing['icon_key'] ?? 'apps');
                            $hostNameStatement = bizcore_database()->prepare(
                                'SELECT u.first_name FROM workspace_members wm JOIN users u ON u.id = wm.user_id
                                 WHERE wm.workspace_id = ? AND wm.role = "host" AND wm.joined_at IS NOT NULL ORDER BY u.id LIMIT 1'
                            );
                            $hostNameStatement->execute([(int) $dashboard['workspace_id']]);
                            $hostFirstName = (string) ($hostNameStatement->fetchColumn() ?: 'Host');
                            $requestMessage = 'Dear ' . $hostFirstName . ",\n\n"
                                . trim((string) $currentUser['first_name'] . ' ' . (string) $currentUser['last_name'])
                                . ' is requesting for you to take a look at ' . (string) $marketplaceListing['name'] . '.';
                        ?>
                        <section class="apps-page-heading">
                            <div><p class="eyebrow"><a href="?view=appzone">AppZone</a> / <?= $h((string) $marketplaceListing['category']) ?></p><h1><?= $h((string) $marketplaceListing['name']) ?></h1><p class="welcome-subtitle">A marketplace demo listing. The named product is not represented as a shipped developer application.</p></div>
                            <a class="button button-outline" href="?view=appzone">Back to AppZone</a>
                        </section>
                        <section class="panel marketplace-detail">
                            <div class="marketplace-detail-hero <?= $listingIcon === 'taskflow' || $listingIcon === 'teamconnect' ? 'is-orange' : '' ?>">
                                <span class="app-icon <?= $h($listingIcon) ?>"><?= $h(strtoupper(substr((string) $marketplaceListing['name'], 0, 1))) ?></span>
                                <div><span class="marketplace-demo-tag">DEMO LISTING</span><h2><?= $h((string) $marketplaceListing['name']) ?></h2><p><?= $h((string) $marketplaceListing['description']) ?></p></div>
                                <strong class="marketplace-detail-price"><?= $listingPrice === 0 ? 'Free' : '$' . number_format($listingPrice / 100, 2) . ' / month' ?></strong>
                            </div>
                            <div class="marketplace-detail-grid">
                                <div>
                                    <h3>About this application</h3>
                                    <p><?= $h((string) $marketplaceListing['description']) ?></p>
                                    <h3>Features listed</h3>
                                    <?php if ($marketplaceListing['features'] === []): ?><p class="empty-state">No product features have been published.</p><?php else: ?><ul class="marketplace-feature-list"><?php foreach ($marketplaceListing['features'] as $feature): ?><li><?= $h((string) $feature) ?></li><?php endforeach; ?></ul><?php endif; ?>
                                    <h3>Screenshots</h3>
                                    <?php if ($marketplaceListing['screenshots'] === []): ?><p class="empty-state">No publisher screenshots have been provided for this demo listing.</p><?php else: ?><div class="marketplace-screenshot-grid"><?php foreach ($marketplaceListing['screenshots'] as $screenshot): ?><img src="<?= $h((string) $screenshot) ?>" alt="<?= $h((string) $marketplaceListing['name']) ?> screenshot" loading="lazy"><?php endforeach; ?></div><?php endif; ?>
                                    <h3>Ratings &amp; reviews</h3>
                                    <p class="marketplace-rating-summary"><?= number_format((float) $marketplaceListing['average_rating'], 1) ?> / 5 · <?= (int) $marketplaceListing['review_count'] ?> reviews</p>
                                    <?php foreach ($marketplaceListing['reviews'] as $review): ?><article class="marketplace-review"><strong><?= $h(trim($review['first_name'] . ' ' . $review['last_name'])) ?> · <?= str_repeat('★', (int) $review['rating']) ?></strong><p><?= $h((string) ($review['review'] ?? '')) ?></p></article><?php endforeach; ?>
                                    <?php if ($listingInstalled): ?><form class="marketplace-review-form" data-marketplace-review-form>
                                        <input type="hidden" name="app_key" value="<?= $h((string) $marketplaceListing['app_key']) ?>">
                                        <label>Rating <select name="rating" required><option value="">Choose rating</option><?php for ($rating = 5; $rating >= 1; $rating--): ?><option value="<?= $rating ?>"><?= $rating ?> star<?= $rating === 1 ? '' : 's' ?></option><?php endfor; ?></select></label>
                                        <label>Review <textarea name="review" maxlength="2000" rows="3" placeholder="Share your experience (optional)"></textarea></label>
                                        <button class="button button-outline" type="submit">Save review</button>
                                    </form><?php endif; ?>
                                </div>
                                <aside class="panel marketplace-purchase-card">
                                    <span class="app-icon <?= $h($listingIcon) ?>"><?= $h(strtoupper(substr((string) $marketplaceListing['name'], 0, 1))) ?></span>
                                    <h3><?= $h((string) $marketplaceListing['name']) ?></h3>
                                    <p>Developer: <?= $h((string) $marketplaceListing['developer']) ?></p>
                                    <p class="marketplace-price-large"><?= $listingPrice === 0 ? 'Free' : '$' . number_format($listingPrice / 100, 2) . ' <small>/ month</small>' ?></p>
                                    <p class="marketplace-terms"><?= $listingPrice > 0 ? 'Recurring monthly subscription. The Host is charged; Team Members are never billed for workspace purchases.' : 'No charge for this listing.' ?></p>
                                    <?php if ($listingInstalled): ?>
                                        <a class="button button-primary" href="?view=apps">Open in Apps</a>
                                    <?php elseif ($listingPrice === 0): ?>
                                        <button class="button button-primary" type="button" data-app-install="<?= $h((string) $marketplaceListing['app_key']) ?>">Install free app</button>
                                    <?php elseif (!$dashboard['is_host']): ?>
                                        <button class="button button-primary" type="button" data-app-request-open data-app-key="<?= $h((string) $marketplaceListing['app_key']) ?>" data-app-name="<?= $h((string) $marketplaceListing['name']) ?>" data-app-description="<?= $h((string) $marketplaceListing['description']) ?>" data-app-icon="<?= $h($listingIcon) ?>" data-request-message="<?= $h($requestMessage) ?>">REQUEST</button>
                                    <?php elseif (!$billingSnapshot['paid_apps']): ?>
                                        <a class="button button-primary" href="?view=billing">Upgrade to purchase</a>
                                        <p class="marketplace-upgrade-note">Paid applications aren’t included in your current membership.</p>
                                    <?php else: ?>
                                        <button class="button button-primary" type="button" data-billing-checkout data-purchase-type="app" data-item-key="<?= $h((string) $marketplaceListing['app_key']) ?>" data-interval="month">Purchase · $<?= number_format($listingPrice / 100, 2) ?>/mo</button>
                                    <?php endif; ?>
                                </aside>
                            </div>
                        </section>
                    <?php elseif ($marketplaceError): ?>
                        <section class="panel empty-state"><h1>AppZone listing unavailable</h1><p><?= $h($marketplaceError) ?></p><a class="button button-outline" href="?view=appzone">Return to AppZone</a></section>
                    <?php else: ?>
                        <section class="apps-page-heading">
                            <div><p class="eyebrow">BIZCORE MARKETPLACE</p><h1>AppZone</h1><p class="welcome-subtitle">Discover independently listed tools for your workspace.</p></div>
                        </section>
                        <?php if ($marketplaceFeatured !== []): ?>
                            <section class="appzone-featured-grid" aria-label="Featured applications">
                                <?php foreach (array_values($marketplaceFeatured) as $featuredIndex => $featured): ?>
                                    <?php $featuredPrice = (int) $featured['price_minor']; ?>
                                    <article class="appzone-featured-banner <?= $featuredIndex === 1 ? 'is-orange' : 'is-blue' ?>">
                                        <div class="appzone-featured-art"><span class="app-icon <?= $h((string) $featured['icon_key']) ?>"><?= $h(strtoupper(substr((string) $featured['name'], 0, 1))) ?></span><span class="appzone-featured-orbit"></span></div>
                                        <div class="appzone-featured-copy"><span>FEATURED APP</span><h2><?= $h((string) $featured['name']) ?></h2><p><?= $h((string) $featured['description']) ?></p><strong><?= $featuredPrice === 0 ? 'Free' : '$' . number_format($featuredPrice / 100, 2) . ' / month' ?></strong><a class="button button-light" href="?view=appzone&amp;app=<?= rawurlencode((string) $featured['app_key']) ?>">View details</a></div>
                                    </article>
                                <?php endforeach; ?>
                            </section>
                        <?php endif; ?>
                        <?php
                            $marketplaceCategories = [
                                '' => 'All Apps',
                                'Productivity' => 'Productivity',
                                'Business' => 'Business',
                                'Communication' => 'Communication',
                                'Finance' => 'Finance',
                                'Utilities' => 'Utilities',
                                'free' => 'Free Apps',
                                'paid' => 'Paid Apps',
                                'popular' => 'Popular Apps',
                                'recent' => 'Recently Added',
                            ];
                            $marketCategory = (string) ($_GET['category'] ?? '');
                            $marketSort = (string) ($_GET['sort'] ?? ($marketCategory === 'recent' ? 'newest' : 'popular'));
                        ?>
                        <form class="panel appzone-toolbar" method="get">
                            <input type="hidden" name="view" value="appzone">
                            <label>Search applications<input type="search" name="q" value="<?= $h((string) ($_GET['q'] ?? '')) ?>" placeholder="Search name, category, or developer"></label>
                            <label>Category<select name="category"><?php foreach ($marketplaceCategories as $categoryKey => $categoryLabel): ?><option value="<?= $h($categoryKey) ?>" <?= $marketCategory === $categoryKey ? 'selected' : '' ?>><?= $h($categoryLabel) ?></option><?php endforeach; ?></select></label>
                            <label>Sort by<select name="sort"><?php foreach (['popular' => 'Popularity', 'newest' => 'Recently added', 'rating' => 'Top rated', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low'] as $sortKey => $sortLabel): ?><option value="<?= $h($sortKey) ?>" <?= $marketSort === $sortKey ? 'selected' : '' ?>><?= $h($sortLabel) ?></option><?php endforeach; ?></select></label>
                            <button class="button button-primary" type="submit">Filter</button>
                        </form>
                        <section class="appzone-catalog-grid" aria-label="AppZone applications">
                            <?php foreach ($marketplaceApplications as $marketApplication): ?>
                                <?php $marketPrice = (int) $marketApplication['price_minor']; ?>
                                <article class="panel appzone-card">
                                    <div class="appzone-card-heading"><span class="app-icon <?= $h((string) $marketApplication['icon_key']) ?>"><?= $h(strtoupper(substr((string) $marketApplication['name'], 0, 1))) ?></span><span class="marketplace-demo-tag">DEMO LISTING</span></div>
                                    <h2><?= $h((string) $marketApplication['name']) ?></h2><p><?= $h((string) $marketApplication['description']) ?></p>
                                    <div class="appzone-card-meta"><span><?= $h((string) $marketApplication['category']) ?></span><span>by <?= $h((string) $marketApplication['developer']) ?></span></div>
                                    <div class="appzone-card-rating"><?= number_format((float) $marketApplication['average_rating'], 1) ?> ★ <span>(<?= (int) $marketApplication['review_count'] ?>)</span><strong><?= $marketPrice === 0 ? 'Free' : '$' . number_format($marketPrice / 100, 2) . '/mo' ?></strong></div>
                                    <a class="button button-outline" href="?view=appzone&amp;app=<?= rawurlencode((string) $marketApplication['app_key']) ?>">View Details</a>
                                </article>
                            <?php endforeach; ?>
                            <?php if ($marketplaceApplications === []): ?><p class="empty-state appzone-empty">No approved AppZone listings match your filters.</p><?php endif; ?>
                        </section>
                    <?php endif; ?>
                    <dialog class="app-request-dialog" id="app-request-dialog">
                        <form method="dialog" class="dialog-close-row"><button class="icon-button" aria-label="Close request dialog"><svg class="icon"><use href="#i-close"/></svg></button></form>
                        <div class="app-request-dialog-heading"><span class="app-icon" data-request-app-icon>?</span><div><h2 data-request-app-name>Request an app</h2><p data-request-app-description></p></div></div>
                        <form data-app-request-form>
                            <input type="hidden" name="app_key">
                            <label for="app-request-message">Message to your Host</label>
                            <textarea id="app-request-message" name="request_message" rows="6" maxlength="2000" required></textarea>
                            <p>Only your Host can purchase this subscription. You will not be charged.</p>
                            <div class="app-request-dialog-actions"><a class="button button-outline" data-request-learn-more href="?view=appzone">Learn More</a><button class="button button-primary" type="submit">Send request</button></div>
                        </form>
                    </dialog>
                <?php elseif ($currentView === 'team'): ?>
                    <?php if (!$dashboard['is_host'] || !$teamData): ?>
                        <section class="panel access-denied"><h1>Team Management</h1><p>Only the Host can view workspace members, invitations, seats, and permissions.</p></section>
                    <?php else: ?>
                        <section class="apps-page-heading"><div><p class="eyebrow">WORKSPACE ADMINISTRATION</p><h1>Team Management</h1><p class="welcome-subtitle">Invite members, manage access, and keep seats within your plan.</p></div><a class="button button-outline" href="?view=billing">Manage seats</a></section>
                        <section class="panel team-seat-summary"><div><strong><?= (int) $teamData['occupied_seats'] ?> / <?= (int) $teamData['seat_limit'] ?></strong><span>occupied workspace seats, including pending invitations</span></div><div class="team-seat-meter"><span style="width:<?= min(100, (int) round($teamData['occupied_seats'] / max(1, $teamData['seat_limit']) * 100)) ?>%"></span></div><p><?= (int) $teamData['team_member_seats_remaining'] ?> Team Member seat(s) remain on <?= $h((string) $billingSnapshot['plan_name']) ?>, plus active seat add-ons.</p></section>
                        <section class="panel team-invite-panel"><div><h2>Invite a Team Member</h2><p>Invitations expire after seven days and reserve an available seat.</p></div><form method="post" action="api.php" class="invite-form"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="team-invite"><input type="hidden" name="return_to" value="index.php?view=team"><label class="sr-only" for="team-invite-email">Team Member email</label><input id="team-invite-email" type="email" name="email" placeholder="name@example.com" required><button class="button button-primary" type="submit">Send invitation</button></form></section>
                        <section class="panel team-list-panel"><div class="panel-heading"><div><h2>Pending invitations</h2><p>Resend to create a fresh, secure invitation link.</p></div></div>
                            <?php foreach ($teamData['invitations'] as $invitation): ?><article class="team-invitation-row"><span><strong><?= $h((string) $invitation['email']) ?></strong><small>Expires <?= $h(date('M j, Y g:i A', strtotime($invitation['expires_at'] . ' UTC'))) ?> UTC</small></span><form method="post" action="api.php"><input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="team-invite"><input type="hidden" name="email" value="<?= $h((string) $invitation['email']) ?>"><input type="hidden" name="return_to" value="index.php?view=team"><button class="button button-outline" type="submit">Resend</button></form><button class="text-danger" type="button" data-team-invitation-cancel="<?= (int) $invitation['id'] ?>">Cancel</button></article><?php endforeach; ?>
                            <?php if ($teamData['invitations'] === []): ?><p class="empty-state">No pending invitations.</p><?php endif; ?>
                        </section>
                        <section class="panel team-list-panel"><div class="panel-heading"><div><h2>Active Team Members</h2><p>Permissions take effect immediately across the workspace.</p></div></div>
                            <?php foreach ($teamData['members'] as $member): ?>
                                <?php $memberPermissions = json_decode((string) $member['permissions'], true); $memberPermissions = is_array($memberPermissions) ? $memberPermissions : []; ?>
                                <article class="team-member-card">
                                    <div class="team-member-heading"><span class="profile-avatar"><?= $h(strtoupper(substr((string) $member['first_name'], 0, 1) . substr((string) $member['last_name'], 0, 1))) ?></span><span><strong><?= $h(trim($member['first_name'] . ' ' . $member['last_name'])) ?></strong><small><?= $h((string) $member['email']) ?></small></span><button class="text-danger" type="button" data-team-member-remove="<?= (int) $member['id'] ?>">Remove member</button></div>
                                    <form class="team-permission-form" data-team-permissions-form>
                                        <input type="hidden" name="member_id" value="<?= (int) $member['id'] ?>">
                                        <?php foreach (['storage' => 'Storage', 'calendar' => 'Calendar', 'apps' => 'Apps', 'documents' => 'Shared documents', 'collaboration' => 'Collaboration'] as $permissionKey => $permissionLabel): ?>
                                            <label><input type="checkbox" name="permissions[<?= $h($permissionKey) ?>]" value="1" <?= !array_key_exists($permissionKey, $memberPermissions) || !empty($memberPermissions[$permissionKey]) ? 'checked' : '' ?>> <?= $h($permissionLabel) ?></label>
                                        <?php endforeach; ?>
                                        <button class="button button-outline" type="submit">Save permissions</button>
                                    </form>
                                </article>
                            <?php endforeach; ?>
                            <?php if ($teamData['members'] === []): ?><p class="empty-state">No active Team Members yet.</p><?php endif; ?>
                        </section>
                    <?php endif; ?>
                <?php elseif ($currentView === 'billing'): ?>
                    <?php if (!$dashboard['is_host']): ?>
                        <section class="panel access-denied"><h1>Membership &amp; Billing</h1><p>Only the Host can view or change workspace membership, subscriptions, payment methods, and receipts.</p></section>
                    <?php else: ?>
                        <section class="apps-page-heading"><div><p class="eyebrow">BIZCORE MEMBERSHIPS</p><h1>Membership &amp; Billing</h1><p class="welcome-subtitle">Manage the plan, allowances, add-ons, and recurring app subscriptions for this workspace.</p></div></section>
                        <?php if (($_GET['checkout'] ?? '') === 'processing'): ?><div class="flash-message flash-warning">Checkout returned. We’re waiting for Stripe’s signed confirmation; paid access is not granted by this redirect.</div><?php elseif (($_GET['checkout'] ?? '') === 'cancelled'): ?><div class="flash-message flash-warning">Checkout was cancelled. No purchase was recorded.</div><?php endif; ?>
                        <?php if (!$stripeStatus = bizcore_billing_config()['configured']): ?><div class="flash-message flash-warning">Stripe test billing is not configured. Set private STRIPE_SECRET_KEY, STRIPE_PUBLISHABLE_KEY, and STRIPE_WEBHOOK_SECRET values, then complete test-mode checkout and webhook validation before production activation.</div><?php endif; ?>
                        <section class="panel current-membership-card"><div><span class="eyebrow">CURRENT MEMBERSHIP</span><h2><?= $h((string) $billingSnapshot['plan_name']) ?><?= $billingSnapshot['trial_expired'] ? ' · Expired' : '' ?></h2><p><?= $billingSnapshot['trial_ends_at'] ? ($billingSnapshot['trial_expired'] ? 'Trial ended ' : 'Trial ends ') . $h(date('M j, Y', strtotime($billingSnapshot['trial_ends_at'] . ' UTC'))) : ($billingSnapshot['current_period_end'] ? 'Next billing date: ' . $h(date('M j, Y', strtotime($billingSnapshot['current_period_end'] . ' UTC'))) : 'No paid subscription is active.') ?></p></div><div class="current-allowance-grid"><span><strong><?= (int) $billingSnapshot['assistant_base_mb'] ?> base + <?= (int) $billingSnapshot['assistant_addon_mb'] ?> additional = <?= (int) $billingSnapshot['assistant_total_mb'] ?> MB</strong>Assistant allowance</span><span><strong><?= (int) $billingSnapshot['storage_base_gb'] ?> base + <?= (int) $billingSnapshot['storage_addon_gb'] ?> additional = <?= (int) $billingSnapshot['storage_total_gb'] ?> GB</strong>Storage allowance</span><span><strong><?= (int) $billingSnapshot['seat_total_limit'] ?> total</strong><?= (int) $billingSnapshot['seat_addon_count'] ?> add-on seats</span><span><strong><?= $billingSnapshot['white_label'] ? 'Included' : 'Not included' ?></strong>White label</span></div></section>
                        <div class="billing-section-heading"><div><h2>Membership plans</h2><p>Recurring subscriptions. Yearly prices are billed once per year.</p></div><label>Billing cycle<select id="billing-interval"><option value="month">Monthly</option><option value="year">Yearly</option></select></label></div>
                        <section class="membership-plan-grid">
                            <?php foreach ($billingPlans as $plan): ?>
                                <?php $planKey = (string) $plan['plan_key']; $planIsCurrent = $planKey === $billingSnapshot['plan_key']; ?>
                                <article class="panel membership-plan-card <?= $planIsCurrent ? 'is-current' : '' ?>">
                                    <?php if ($planIsCurrent): ?><span class="membership-current-badge">CURRENT PLAN</span><?php endif; ?>
                                    <h3><?= $h((string) $plan['name']) ?></h3><div class="plan-price-month" data-month-price><?= $planKey === 'free_trial' ? '$0 <small>/ month</small>' : '$' . number_format((int) $plan['monthly_price_minor'] / 100, 2) . ' <small>/ month</small>' ?></div><div class="plan-price-year" data-year-price hidden><?= $plan['yearly_price_minor'] === null ? 'Not available yearly' : '$' . number_format((int) $plan['yearly_price_minor'] / 100, 2) . ' <small>/ year</small>' ?></div>
                                    <ul><li><?= (int) $plan['assistant_allowance_mb'] ?> MB Assistant allowance</li><li><?= (int) $plan['storage_limit_gb'] ?> GB storage</li><li><?= (int) $plan['seat_limit'] ?> total seat<?= (int) $plan['seat_limit'] === 1 ? '' : 's' ?></li><li><?= !empty($plan['white_label']) ? 'White label included' : 'No white label' ?></li><li><?= $h((string) $plan['support_level'] === '24_hour' ? '24-hour support' : 'Limited support') ?></li><li><?= !empty($plan['paid_apps']) ? 'Paid AppZone apps included' : 'No paid apps' ?></li></ul>
                                    <?php if ($planKey === 'free_trial'): ?><button class="button button-outline" type="button" disabled><?= $planIsCurrent ? 'Current plan' : '30-day trial' ?></button><?php elseif ($billingSnapshot['subscription_id'] !== null && $billingSnapshot['plan_key'] !== 'free_trial' && !$billingSnapshot['trial_expired']): ?><button class="button <?= $planIsCurrent ? 'button-outline' : 'button-primary' ?>" type="button" data-billing-change-plan data-item-key="<?= $h($planKey) ?>" data-interval="month" data-is-current-plan="<?= $planIsCurrent ? 'true' : 'false' ?>" data-current-interval="<?= $h((string) $billingSnapshot['billing_interval']) ?>" data-month-label="<?= $planIsCurrent ? 'Change billing' : '$' . number_format((int) $plan['monthly_price_minor'] / 100, 2) . '/mo' ?>" data-year-label="<?= $planIsCurrent ? 'Change billing' : '$' . number_format((int) $plan['yearly_price_minor'] / 100, 2) . '/yr' ?>" <?= $planIsCurrent && $billingSnapshot['billing_interval'] === 'month' ? 'disabled' : '' ?>><?= $planIsCurrent && $billingSnapshot['billing_interval'] === 'month' ? 'Current plan' : ($planIsCurrent ? 'Change billing' : 'Change plan') ?></button><?php elseif ($planIsCurrent): ?><button class="button button-outline" type="button" disabled>Current plan</button><?php else: ?><button class="button button-primary" type="button" data-billing-checkout data-purchase-type="plan" data-item-key="<?= $h($planKey) ?>" data-interval="month" data-month-label="$<?= number_format((int) $plan['monthly_price_minor'] / 100, 2) ?>/mo" data-year-label="$<?= number_format((int) $plan['yearly_price_minor'] / 100, 2) ?>/yr">Choose plan</button><?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </section>
                        <section class="billing-addons-section">
                            <div class="billing-section-heading"><div><h2>Membership add-ons</h2><p>Recurring allowance subscriptions. Add multiple packages where permitted.</p></div></div>
                            <?php foreach (['seat' => 'Additional Team Seats', 'assistant_mb' => 'Assistant upgrades', 'storage_gb' => 'Storage upgrades'] as $addonKind => $addonHeading): ?>
                                <div class="addon-group"><h3><?= $h($addonHeading) ?></h3><div class="addon-grid">
                                    <?php foreach ($billingAddons as $addon): if ($addon['allowance_kind'] !== $addonKind) continue; ?>
                                        <article class="panel addon-card"><div><strong><?= $h((string) $addon['name']) ?></strong><small><?= '$' . number_format((int) $addon['monthly_price_minor'] / 100, 2) ?>/mo · $<?= number_format((int) $addon['yearly_price_minor'] / 100, 2) ?>/yr</small></div><button class="button button-outline" type="button" data-billing-checkout data-purchase-type="addon" data-item-key="<?= $h((string) $addon['addon_key']) ?>" data-interval="month">Add</button></article>
                                    <?php endforeach; ?>
                                </div></div>
                            <?php endforeach; ?>
                        </section>
                        <?php if ($billingSubscriptions !== [] || $billingAppSubscriptions !== []): ?>
                            <section class="panel billing-active-subscriptions"><div class="panel-heading"><div><h2>Active subscriptions</h2><p>Canceling stops renewal at the end of the current billing period.</p></div><button class="button button-outline" type="button" data-billing-portal>Manage payment method, receipts, or plan</button></div>
                                <?php foreach ($billingSubscriptions as $subscription): ?><article class="billing-subscription-row"><span><strong><?= $h((string) $subscription['plan_name']) ?><?= $subscription['item_keys'] ? ' · ' . $h((string) $subscription['item_keys']) : '' ?></strong><small><?= $h(ucfirst((string) $subscription['status'])) ?><?= $subscription['current_period_end'] ? ' · Renews ' . $h(date('M j, Y', strtotime($subscription['current_period_end'] . ' UTC'))) : '' ?><?= !empty($subscription['cancel_at_period_end']) ? ' · Cancellation scheduled' : '' ?></small></span><?php if (empty($subscription['cancel_at_period_end']) && $subscription['status'] === 'active'): ?><button class="text-danger" type="button" data-billing-cancel="<?= (int) $subscription['id'] ?>">Cancel at period end</button><?php endif; ?></article><?php endforeach; ?>
                                <?php foreach ($billingAppSubscriptions as $subscription): ?><article class="billing-subscription-row"><span><strong><?= $h((string) $subscription['application_name']) ?></strong><small><?= $h(ucfirst((string) $subscription['status'])) ?> · $<?= number_format((int) $subscription['price_minor'] / 100, 2) ?>/month<?= $subscription['current_period_end'] ? ' · Renews ' . $h(date('M j, Y', strtotime($subscription['current_period_end'] . ' UTC'))) : '' ?></small></span><?php if (empty($subscription['cancel_at_period_end']) && $subscription['status'] === 'active'): ?><button class="text-danger" type="button" data-billing-app-cancel="<?= (int) $subscription['id'] ?>">Cancel at period end</button><?php endif; ?></article><?php endforeach; ?>
                            </section>
                        <?php endif; ?>
                        <section class="panel billing-history"><div class="panel-heading"><div><h2>Billing history</h2><p>Payments and invoice receipts recorded from Stripe webhooks.</p></div></div>
                            <?php foreach ($billingPayments as $payment): $paymentMetadata = json_decode((string) ($payment['metadata'] ?? ''), true); ?>
                                <article class="billing-subscription-row"><span><strong><?= strtoupper($h((string) $payment['currency'])) ?> <?= number_format((int) $payment['amount_minor'] / 100, 2) ?></strong><small><?= $h(ucfirst((string) $payment['status'])) ?> · <?= $h(date('M j, Y g:i A', strtotime($payment['created_at'] . ' UTC'))) ?> UTC</small></span><?php if (is_array($paymentMetadata) && !empty($paymentMetadata['receipt_url'])): ?><a class="button button-outline" href="<?= $h((string) $paymentMetadata['receipt_url']) ?>" target="_blank" rel="noopener">View receipt</a><?php endif; ?></article>
                            <?php endforeach; ?>
                            <?php if ($billingPayments === []): ?><p class="empty-state">No Stripe payments have been recorded.</p><?php endif; ?>
                        </section>
                    <?php endif; ?>
                <?php elseif ($currentView === 'apps' && !$canAccessApps): ?>
                    <section class="panel access-denied"><h1>Apps access unavailable</h1><p>Your Host has disabled applications for this workspace account.</p></section>
                <?php elseif ($currentView === 'apps'): ?>
                    <section class="apps-page-heading">
                        <div><p class="eyebrow">YOUR WORKSPACE</p><h1>Apps</h1><p class="welcome-subtitle">Open your installed tools or request more for this workspace.</p></div>
                        <a class="button button-outline" href="?view=assistant">Open BIZCORE Assistant</a>
                    </section>
                    <?php
                        $launchedApp = null;
                        foreach ($applicationCatalog as $catalogItem) {
                            if ($catalogItem['app_key'] === (string) ($_GET['launch'] ?? '')) {
                                $launchedApp = $catalogItem;
                                break;
                            }
                        }
                    ?>
                    <?php if ($launchedApp): ?><section class="panel app-launch-panel"><div class="app-icon <?= $h($launchedApp['icon_key']) ?>"><?= $h(strtoupper(substr($launchedApp['name'], 0, 1))) ?></div><div><h2><?= $h($launchedApp['name']) ?></h2><p><?= $h($launchedApp['description']) ?></p><small><?= $launchedApp['installation_id'] === null ? 'Install or request access from the catalog below.' : 'This is a demo catalog app; its full workflow is not part of this phase.' ?></small></div></section><?php endif; ?>
                    <?php if ($pendingApplicationRequests !== []): ?>
                    <section class="panel app-request-panel" id="requests"><div class="panel-heading"><div><h2>Application purchase requests</h2><p>Only your Host account will be charged for a purchase.</p></div></div>
                        <?php foreach ($pendingApplicationRequests as $request): ?>
                            <article class="app-request-row app-request-detail-row">
                                <span class="app-icon <?= $h((string) $request['icon_key']) ?>"><?= $h(strtoupper(substr((string) $request['application_name'], 0, 1))) ?></span>
                                <div class="app-request-detail-copy">
                                    <strong><?= $h(trim($request['first_name'] . ' ' . $request['last_name'])) ?> requested <a href="?view=appzone&amp;app=<?= rawurlencode((string) $request['app_key']) ?>"><?= $h((string) $request['application_name']) ?></a></strong>
                                    <p><?= $h((string) $request['application_description']) ?></p>
                                    <small><?= $h((string) $request['email']) ?> · $<?= number_format((int) $request['price_minor'] / 100, 2) ?> / month</small>
                                    <blockquote><?= nl2br(str_replace(
                                        $h((string) $request['application_name']),
                                        '<a href="?view=appzone&amp;app=' . rawurlencode((string) $request['app_key']) . '">' . $h((string) $request['application_name']) . '</a>',
                                        $h((string) $request['request_message'])
                                    )) ?></blockquote>
                                </div>
                                <a class="button button-outline" href="?view=appzone&amp;app=<?= rawurlencode((string) $request['app_key']) ?>">Learn More</a>
                                <?php if (!$billingSnapshot['paid_apps']): ?>
                                    <a class="button button-primary" href="?view=billing">Upgrade to purchase</a>
                                <?php elseif ($request['status'] === 'pending'): ?>
                                    <button type="button" class="button button-primary" data-billing-checkout data-purchase-type="app" data-item-key="<?= $h((string) $request['app_key']) ?>" data-interval="month" data-request-id="<?= (int) $request['id'] ?>">Purchase · $<?= number_format((int) $request['price_minor'] / 100, 2) ?>/mo</button>
                                    <button type="button" class="text-danger" data-app-review="<?= (int) $request['id'] ?>" data-decision="reject">Reject</button>
                                <?php else: ?>
                                    <span class="app-status">Checkout in progress</span>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </section>
                    <?php endif; ?>
                    <section class="apps-toolbar panel">
                        <label class="app-search-box"><span>Search apps</span><input type="search" data-app-search placeholder="Search by name, category, or developer"></label>
                        <nav class="app-category-tabs" aria-label="Filter applications"><button type="button" class="is-selected" data-app-category="all">All apps</button><button type="button" data-app-category="Productivity">Productivity</button><button type="button" data-app-category="Project management">Project management</button><button type="button" data-app-category="Finance">Finance</button><button type="button" data-app-category="Sales">Sales</button><button type="button" data-app-category="Marketing">Marketing</button><button type="button" data-app-category="Communication">Communication</button><button type="button" data-app-category="Analytics">Analytics</button></nav>
                    </section>
                    <section class="app-catalog-grid" data-app-catalog>
                        <?php foreach ($applicationCatalog as $application): ?>
                            <?php
                                $appInstalled = $application['installation_id'] !== null;
                                $appTarget = match ($application['app_key']) {
                                    'wordbase' => '?view=documents&type=document',
                                    'spreadsheets' => '?view=documents&type=spreadsheet',
                                    'notes' => '?view=documents&type=note',
                                    'calendar' => '?view=calendar',
                                    default => '?view=apps&launch=' . rawurlencode($application['app_key']),
                                };
                                $appSettings = json_decode((string) ($application['settings_json'] ?? '{}'), true);
                            ?>
                            <article class="panel app-card" data-app-card data-app-name="<?= $h(mb_strtolower($application['name'] . ' ' . $application['category'] . ' ' . $application['developer'])) ?>" data-app-category-value="<?= $h($application['category']) ?>">
                                <div class="app-card-heading"><span class="app-icon <?= $h($application['icon_key']) ?>"><?= $h(strtoupper(substr($application['name'], 0, 1))) ?></span><span class="app-status <?= $appInstalled ? 'is-installed' : '' ?>"><?= $appInstalled ? 'Installed' : 'Available' ?></span></div>
                                <h2><?= $h($application['name']) ?></h2><p><?= $h((string) $application['description']) ?></p>
                                <div class="app-card-meta"><span><?= $h((string) $application['category']) ?></span><span>by <?= $h((string) $application['developer']) ?></span><strong><?= $h((string) $application['price_label']) ?></strong></div>
                                <div class="app-card-actions">
                                    <?php if ($appInstalled): ?>
                                        <a class="button button-primary" href="<?= $h($appTarget) ?>">Open</a>
                                        <?php if ($dashboard['is_host']): ?><button type="button" class="button button-outline" data-app-settings="<?= $h($application['app_key']) ?>" data-settings="<?= $h(json_encode($appSettings ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">Settings</button><?php endif; ?>
                                        <?php if (empty($application['mandatory']) && $dashboard['is_host']): ?><button type="button" class="text-danger" data-app-uninstall="<?= $h($application['app_key']) ?>">Uninstall</button><?php endif; ?>
                                    <?php else: ?>
                                        <?php if ((int) $application['price_minor'] === 0): ?>
                                            <button type="button" class="button button-outline" data-app-install="<?= $h($application['app_key']) ?>">Install free app</button>
                                        <?php elseif (!$dashboard['is_host']): ?>
                                            <a class="button button-outline" href="?view=appzone&amp;app=<?= rawurlencode((string) $application['app_key']) ?>">REQUEST</a>
                                        <?php elseif (!$billingSnapshot['paid_apps']): ?>
                                            <a class="button button-outline" href="?view=billing">Upgrade to purchase</a>
                                        <?php else: ?>
                                            <a class="button button-outline" href="?view=appzone&amp;app=<?= rawurlencode((string) $application['app_key']) ?>">Purchase</a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                        <p class="empty-state app-catalog-empty" hidden>No matching applications.</p>
                    </section>
                <?php elseif ($currentView === 'assistant'): ?>
                    <section class="assistant-page" id="assistant-page">
                        <aside class="assistant-history panel">
                            <div class="assistant-history-heading"><div><p class="eyebrow">YOUR WORKSPACE</p><h1>Chats</h1></div><button type="button" class="button button-primary" data-assistant-new>New chat</button></div>
                            <form method="get" class="assistant-search-form"><input type="hidden" name="view" value="assistant"><label class="sr-only" for="assistant-search">Search conversations</label><input id="assistant-search" type="search" name="q" value="<?= $h((string) ($_GET['q'] ?? '')) ?>" placeholder="Search conversations"></form>
                            <nav class="assistant-history-list" aria-label="Conversation history">
                                <?php foreach ($assistantConversations as $conversation): ?>
                                    <a class="<?= $assistantConversation && (int) $assistantConversation['id'] === (int) $conversation['id'] ? 'is-selected' : '' ?>" href="?view=assistant&conversation=<?= (int) $conversation['id'] ?>">
                                        <strong><?= $h($conversation['title']) ?></strong><small><?= $h(mb_substr((string) ($conversation['last_message'] ?? ''), 0, 72)) ?></small>
                                    </a>
                                <?php endforeach; ?>
                                <?php if ($assistantConversations === []): ?><p class="empty-state">Your conversations will appear here.</p><?php endif; ?>
                            </nav>
                        </aside>
                        <section class="assistant-chat panel" data-assistant-chat data-conversation-id="<?= (int) ($assistantConversation['id'] ?? 0) ?>">
                            <header class="assistant-chat-header"><div><span class="app-icon assistant-brand-icon">✦</span><span><strong>BIZCORE Assistant</strong><small><?= $assistantConfigured ? 'Ready to help with your work' : 'AI provider setup required' ?></small></span></div><div><button type="button" class="button button-outline" data-assistant-apps-open aria-expanded="false">Apps</button><?php if ($assistantConversation): ?><button type="button" class="icon-button" data-assistant-delete="<?= (int) $assistantConversation['id'] ?>" aria-label="Delete conversation">×</button><?php endif; ?></div></header>
                            <?php if (!$assistantConfigured): ?><div class="assistant-config-warning" role="status">Assistant replies are unavailable until the private server environment has <code>AI_API_KEY</code>, <code>AI_API_BASE_URL</code>, and <code>AI_MODEL</code> configured. No sample or fallback replies are generated.</div><?php endif; ?>
                            <?php if ($assistantError): ?><div class="flash-message flash-warning" role="alert"><?= $h($assistantError) ?></div><?php endif; ?>
                            <div class="assistant-message-list" data-assistant-messages aria-live="polite">
                                <?php if ($assistantMessages === []): ?>
                                    <div class="assistant-welcome"><span class="assistant-welcome-icon">✦</span><h2>What would you like to work on?</h2><p>Ask a question, draft a business message, summarize a file, or plan your next steps.</p></div>
                                <?php else: ?>
                                    <?php foreach ($assistantMessages as $message): ?>
                                        <article class="assistant-message <?= $message['role'] === 'user' ? 'is-user' : 'is-assistant' ?>" data-message-id="<?= (int) $message['id'] ?>">
                                            <div class="assistant-message-bubble"><?= nl2br($h($message['content'])) ?></div>
                                            <?php if (!empty($message['attachments'])): ?><small class="assistant-attachment-label">Attached: <?= $h((string) $message['attachments']) ?></small><?php endif; ?>
                                            <?php if ($message['role'] === 'assistant'): ?><div class="assistant-message-actions"><button type="button" data-copy-response>Copy</button><button type="button" data-assistant-regenerate>Regenerate</button><button type="button" data-assistant-feedback="1" <?= (int) ($message['feedback'] ?? 0) === 1 ? 'aria-pressed="true"' : '' ?> aria-label="Helpful response">👍</button><button type="button" data-assistant-feedback="-1" <?= (int) ($message['feedback'] ?? 0) === -1 ? 'aria-pressed="true"' : '' ?> aria-label="Unhelpful response">👎</button></div><?php endif; ?>
                                            <?php if ($message['role'] === 'user' && $message['status'] === 'failed'): ?><p class="assistant-message-error">The AI request failed. Retry this message from the composer.</p><?php endif; ?>
                                        </article>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <div class="assistant-apps-drawer" data-assistant-apps-drawer hidden>
                                <div class="assistant-apps-drawer-heading"><div><p class="eyebrow">CONNECTED TOOLS</p><h2>Your apps</h2></div><button type="button" class="icon-button" data-assistant-apps-close aria-label="Close apps drawer">×</button></div>
                                <label>Search Apps<input type="search" data-assistant-app-search placeholder="Find an installed app"></label>
                                <nav class="assistant-apps-tabs"><button type="button" class="is-selected" data-assistant-app-category="all">All</button><button type="button" data-assistant-app-category="Productivity">Productivity</button></nav>
                                <div class="assistant-app-quick-list">
                                    <?php foreach ($applicationCatalog as $application): if ($application['installation_id'] === null) { continue; } ?>
                                        <?php $quickTarget = match ($application['app_key']) { 'wordbase' => '?view=documents&type=document', 'spreadsheets' => '?view=documents&type=spreadsheet', 'notes' => '?view=documents&type=note', 'calendar' => '?view=calendar', default => '?view=apps&launch=' . rawurlencode($application['app_key']) }; ?>
                                        <a href="<?= $h($quickTarget) ?>" data-assistant-app-row data-app-search-value="<?= $h(mb_strtolower($application['name'])) ?>" data-app-category-value="<?= $h($application['category']) ?>"><span class="app-icon <?= $h($application['icon_key']) ?>"><?= $h(strtoupper(substr($application['name'], 0, 1))) ?></span><strong><?= $h($application['name']) ?></strong><span>Open</span></a>
                                    <?php endforeach; ?>
                                </div>
                                <div class="assistant-quick-tools"><h3>Quick tools</h3><button type="button" data-quick-note>Create Note</button><a href="?view=apps&launch=taskflow">Track Task</a><a href="?view=calendar&new_event=1">New Event</a></div>
                                <div class="assistant-explore-banner"><strong>Explore more apps</strong><p>Discover tools available for your workspace.</p><a class="button button-primary" href="?view=apps">Go to Apps</a></div>
                            </div>
                            <div class="assistant-usage">
                                <?php $usagePercent = min(100, (int) round($assistantUsage['used_bytes'] * 100 / max(1, $assistantUsage['allowance_bytes']))); ?>
                                <div><strong>Monthly assistant allowance</strong><span><?= $h(number_format($assistantUsage['used_bytes'] / $assistantUsage['unit_bytes'], 3)) ?> MiB used · <?= $h(number_format($assistantUsage['remaining_bytes'] / $assistantUsage['unit_bytes'], 3)) ?> MiB remaining</span></div>
                                <progress max="100" value="<?= $usagePercent ?>" aria-label="<?= $usagePercent ?> percent of monthly assistant allowance used"></progress>
                                <details><summary>Usage history</summary><div class="assistant-usage-history"><?php foreach (array_slice($assistantUsage['history'], 0, 8) as $usage): ?><p><span><?= $h(date('M j, g:i A', strtotime($usage['created_at'] . ' UTC'))) ?> · <?= $h($usage['status']) ?></span><span><?= $usage['input_tokens'] === null && $usage['output_tokens'] === null ? 'tokens not reported' : (int) ($usage['input_tokens'] ?? 0) . ' in / ' . (int) ($usage['output_tokens'] ?? 0) . ' out tokens' ?> · <?= $usage['provider_cost'] === null ? 'cost not reported' : '$' . number_format((float) $usage['provider_cost'], 6) ?></span></p><?php endforeach; ?><?php if ($assistantUsage['history'] === []): ?><p>No requests yet.</p><?php endif; ?></div></details>
                            </div>
                            <form class="assistant-composer" data-assistant-form enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="assistant-send">
                                <?php foreach (['calendar' => 'Calendar', 'documents' => 'Wordbase &amp; spreadsheets', 'notes' => 'Notes', 'storage' => 'Storage'] as $contextKey => $contextLabel): ?><label class="assistant-context"><input type="checkbox" name="context[]" value="<?= $h($contextKey) ?>"> <?= $contextLabel ?></label><?php endforeach; ?>
                                <textarea name="message" rows="2" maxlength="20000" required placeholder="Message BIZCORE Assistant…" aria-label="Message BIZCORE Assistant"></textarea>
                                <div class="assistant-composer-actions"><label class="assistant-attach">Attach text files<input type="file" name="attachments[]" accept=".txt,.csv,.md,.json,text/plain,text/csv,text/markdown,application/json" multiple></label><small>Up to 4 files, 2 MB each · Your workspace data is read-only here</small><button class="button button-primary" type="submit" <?= !$assistantConfigured ? 'disabled' : '' ?>>Send</button></div>
                                <div class="assistant-send-error" data-assistant-error role="alert" hidden></div>
                            </form>
                        </section>
                    </section>
                <?php elseif ($currentView === 'messages'): ?>
                    <section class="calendar-heading"><div><p class="eyebrow">WORKSPACE</p><h1>Messages</h1><p class="welcome-subtitle">Messages shared with active workspace members.</p></div><button class="button button-primary" type="button" data-new-type="message">New message</button></section>
                    <?php if ($workspaceMessagesError): ?><section class="panel access-denied"><p><?= $h($workspaceMessagesError) ?></p></section><?php else: ?><section class="panel message-list"><?php if ($workspaceMessages === []): ?><p class="empty-state">No workspace messages yet.</p><?php else: ?><?php foreach ($workspaceMessages as $message): ?><article><h2><?= $h($message['subject']) ?></h2><p><?= nl2br($h($message['body'])) ?></p><small><?= $h(trim($message['first_name'] . ' ' . $message['last_name'])) ?> · <?= $h(date('M j, Y g:i A', strtotime($message['created_at'] . ' UTC'))) ?> UTC</small></article><?php endforeach; ?><?php endif; ?></section><?php endif; ?>
                <?php elseif ($currentView === 'storage'): ?>
                    <section class="calendar-heading storage-heading">
                        <div><p class="eyebrow">CLOUD STORAGE</p><h1><?= $h($storageView === 'drives' ? 'My Drives' : ($storageDrive['drive_name'] ?? 'Storage')) ?></h1><p class="welcome-subtitle">Private workspace files stored securely in Cloudflare R2.</p></div>
                        <?php if ($storageDrive && $storageView === 'drive'): ?>
                            <div class="storage-heading-actions">
                                <button class="button button-outline" type="button" data-storage-folder-new data-drive-id="<?= (int) $storageDrive['id'] ?>" data-folder-id="<?= $storageFolderId ?? '' ?>">New folder</button>
                                <button class="button button-primary" type="button" data-new-type="file">Upload files</button>
                            </div>
                        <?php else: ?>
                            <button class="button button-primary" type="button" data-storage-create-drive>Create drive</button>
                        <?php endif; ?>
                    </section>
                    <?php if ($storageError): ?><div class="flash-message error" role="alert"><?= $h($storageError) ?></div><?php endif; ?>
                    <?php if (!bizcore_r2_is_configured()): ?><div class="flash-message warning" role="status">Cloudflare R2 is not configured. Add the R2 settings to the private server environment to enable cloud uploads and previews. Existing legacy files remain accessible.</div><?php endif; ?>
                    <?php if ($storageQuota && $storageView !== 'drives'): ?>
                        <section class="storage-quota panel" aria-label="Storage allowance">
                            <div><strong>Storage</strong><span><?= $h($formatSize($storageQuota['used_bytes'])) ?> used of <?= $h($formatSize($storageQuota['total_bytes'])) ?></span></div>
                            <progress max="100" value="<?= (int) $storageQuota['usage_percent'] ?>" aria-label="<?= (int) $storageQuota['usage_percent'] ?> percent storage used"></progress>
                            <small><?= $h($formatSize($storageQuota['available_bytes'])) ?> available · <?= $h(ucwords(str_replace('_', ' ', $storageQuota['plan']))) ?> plan<?= $storageQuota['additional_bytes'] > 0 ? ' · +' . $h($formatSize($storageQuota['additional_bytes'])) . ' purchased' : '' ?></small>
                            <?php if ($storageQuota['warning']): ?><p role="status">Storage is at or above the <?= (int) $storageQuota['warning_threshold'] ?>% warning threshold.</p><?php endif; ?>
                        </section>
                    <?php endif; ?>
                    <nav class="storage-tabs" aria-label="Storage navigation">
                        <?php foreach (['recent' => 'Recent files', 'favorites' => 'Favorites', 'drive' => 'My Drive', 'shared' => 'Shared with me', 'drives' => 'My Drives', 'trash' => 'Trash'] as $tabKey => $tabLabel): ?>
                            <a class="<?= $storageView === $tabKey ? 'is-active' : '' ?>" href="?view=storage&tab=<?= $h($tabKey) ?><?= $storageDrive ? '&drive=' . (int) $storageDrive['id'] : '' ?>"><?= $h($tabLabel) ?></a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if ($storageView === 'drives'): ?>
                        <section class="panel storage-drive-list">
                            <?php if ($storageDrives === []): ?><p class="empty-state">No drives are provisioned for this account yet.</p>
                            <?php else: ?>
                                <?php foreach ($storageDrives as $drive): ?>
                                    <a class="storage-drive-card" href="?view=storage&tab=drive&drive=<?= (int) $drive['id'] ?>"><svg class="icon"><use href="#i-folder"/></svg><span><strong><?= $h($drive['drive_name']) ?></strong><small><?= $h($drive['workspace_name']) ?> · Drive <?= (int) $drive['drive_number'] ?></small></span><svg class="icon"><use href="#i-arrow-up-right"/></svg></a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($storageDrive): ?>
                        <section class="panel storage-browser" id="storage-browser" data-drive-id="<?= (int) $storageDrive['id'] ?>" data-folder-id="<?= $storageFolderId ?? '' ?>">
                            <div class="storage-toolbar">
                                <form method="get" class="storage-search-form">
                                    <input type="hidden" name="view" value="storage"><input type="hidden" name="tab" value="<?= $h($storageView) ?>"><input type="hidden" name="drive" value="<?= (int) $storageDrive['id'] ?>">
                                    <?php if ($storageFolderId): ?><input type="hidden" name="folder" value="<?= (int) $storageFolderId ?>"><?php endif; ?>
                                    <?php if ($storageView === 'shared' && $storageSharedFolderPath !== []): ?><input type="hidden" name="shared_folder" value="<?= $storageSharedFolderId ?>"><?php endif; ?>
                                    <label class="sr-only" for="storage-search">Search files</label><input id="storage-search" name="q" value="<?= $h($storageSearch) ?>" placeholder="Search files">
                                    <select name="sort" aria-label="Sort files"><option value="updated" <?= $storageSort === 'updated' ? 'selected' : '' ?>>Last modified</option><option value="name" <?= $storageSort === 'name' ? 'selected' : '' ?>>Name</option><option value="size" <?= $storageSort === 'size' ? 'selected' : '' ?>>File size</option></select>
                                    <button class="button button-outline" type="submit">Search</button>
                                </form>
                                <?php if (count($storageDrives) > 1): ?><label class="storage-drive-select">Drive <select onchange="window.location.href='?view=storage&tab=<?= $h($storageView) ?>&drive='+this.value"><option value="">Choose drive</option><?php foreach ($storageDrives as $driveOption): ?><option value="<?= (int) $driveOption['id'] ?>" <?= (int) $driveOption['id'] === (int) $storageDrive['id'] ? 'selected' : '' ?>><?= $h($driveOption['drive_name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                                <div class="storage-layout-switch" role="group" aria-label="File layout"><button type="button" data-storage-layout="list" aria-pressed="true">List</button><button type="button" data-storage-layout="grid" aria-pressed="false">Grid</button></div>
                            </div>
                            <?php if ($storageView === 'drive'): ?>
                                <nav class="storage-breadcrumbs" aria-label="Folder path"><a href="?view=storage&tab=drive&drive=<?= (int) $storageDrive['id'] ?>"><?= $h($storageDrive['drive_name']) ?></a>
                                    <?php foreach ($storageBreadcrumbs as $crumb): ?><span aria-hidden="true">/</span><a href="?view=storage&tab=drive&drive=<?= (int) $storageDrive['id'] ?>&folder=<?= (int) $crumb['id'] ?>"><?= $h($crumb['name']) ?></a><?php endforeach; ?>
                                </nav>
                            <?php elseif ($storageView === 'shared' && $storageSharedFolderPath !== []): ?>
                                <nav class="storage-breadcrumbs" aria-label="Shared folder path"><a href="?view=storage&tab=shared">Shared with me</a><?php foreach ($storageSharedFolderPath as $crumb): ?><span aria-hidden="true">/</span><a href="?view=storage&tab=shared&drive=<?= (int) $storageDrive['id'] ?>&shared_folder=<?= (int) $crumb['id'] ?>"><?= $h($crumb['name']) ?></a><?php endforeach; ?></nav>
                            <?php endif; ?>
                            <?php if ($storageView === 'drive' && $storageFolders !== []): ?>
                                <div class="storage-folder-grid">
                                    <?php foreach ($storageFolders as $folder): ?>
                                        <article class="storage-folder-card" data-storage-search-row data-search-name="<?= $h(strtolower($folder['name'])) ?>">
                                            <a href="?view=storage&tab=drive&drive=<?= (int) $storageDrive['id'] ?>&folder=<?= (int) $folder['id'] ?>"><svg class="icon"><use href="#i-folder"/></svg><strong><?= $h($folder['name']) ?></strong></a>
                                            <div><button type="button" data-storage-folder-action="rename" data-folder-id="<?= (int) $folder['id'] ?>" data-folder-name="<?= $h($folder['name']) ?>">Rename</button><button type="button" data-storage-folder-action="move" data-folder-id="<?= (int) $folder['id'] ?>">Move</button><button type="button" data-storage-folder-action="share" data-folder-id="<?= (int) $folder['id'] ?>">Share</button><button type="button" data-storage-folder-action="trash" data-folder-id="<?= (int) $folder['id'] ?>">Trash</button></div>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($storageView === 'shared' && $storageFolders !== []): ?>
                                <div class="storage-folder-grid">
                                    <?php foreach ($storageFolders as $folder): ?><article class="storage-folder-card" data-storage-search-row data-search-name="<?= $h(strtolower($folder['name'])) ?>"><a href="?view=storage&tab=shared&drive=<?= (int) $storageDrive['id'] ?>&shared_folder=<?= (int) $folder['id'] ?>"><svg class="icon"><use href="#i-folder"/></svg><strong><?= $h($folder['name']) ?></strong></a></article><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($storageView === 'trash' && $storageDeletedFolders !== []): ?>
                                <h2>Deleted folders</h2><div class="storage-folder-grid">
                                    <?php foreach ($storageDeletedFolders as $folder): ?><article class="storage-folder-card"><span><svg class="icon"><use href="#i-folder"/></svg><strong><?= $h($folder['name']) ?></strong></span><div><button type="button" data-storage-folder-action="restore" data-folder-id="<?= (int) $folder['id'] ?>">Restore</button><button type="button" data-storage-folder-action="purge" data-folder-id="<?= (int) $folder['id'] ?>">Delete permanently</button></div></article><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($storageView === 'shared' && $storageSharedFolderPath === [] && $storageSharedFolders !== []): ?>
                                <h2>Shared folders</h2><div class="storage-folder-grid">
                                    <?php foreach ($storageSharedFolders as $sharedFolder): ?><article class="storage-folder-card"><a href="?view=storage&tab=shared&drive=<?= (int) $storageDrive['id'] ?>&shared_folder=<?= (int) $sharedFolder['id'] ?>"><svg class="icon"><use href="#i-folder"/></svg><strong><?= $h($sharedFolder['name']) ?></strong></a><small>Shared by <?= $h(trim($sharedFolder['first_name'] . ' ' . $sharedFolder['last_name'])) ?> · <?= $h($sharedFolder['permission']) ?></small></article><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <div class="storage-table-wrap">
                                <table class="file-table storage-file-table"><thead><tr><th>Name</th><th>Type</th><th>Size</th><th>Modified</th><th>Actions</th></tr></thead><tbody id="storage-file-list">
                                    <?php foreach ($storageFiles as $file): ?>
                                        <?php
                                            $storagePermission = (string) ($file['permission'] ?? '');
                                            $fileExtension = strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION));
                                            $previewable = in_array($fileExtension, ['pdf', 'png', 'jpg', 'jpeg', 'txt', 'csv', 'docx', 'xlsx'], true);
                                        ?>
                                        <tr data-storage-search-row data-search-name="<?= $h(strtolower($file['name'])) ?>">
                                            <td><span class="storage-file-name"><svg class="icon"><use href="#i-file"/></svg><?= $h($file['name']) ?></span></td>
                                            <td><?= $h(strtoupper($fileExtension ?: 'FILE')) ?></td>
                                            <td><?= $h($formatSize((int) $file['size_bytes'])) ?></td>
                                            <td><?= $h(date('M j, Y g:i A', strtotime($file['updated_at'] . ' UTC'))) ?> UTC</td>
                                            <td class="storage-actions">
                                                <?php if ($storageView === 'trash'): ?>
                                                    <button type="button" data-storage-file-action="restore" data-file-id="<?= (int) $file['id'] ?>">Restore</button>
                                                    <button type="button" data-storage-file-action="purge" data-file-id="<?= (int) $file['id'] ?>">Delete permanently</button>
                                                <?php else: ?>
                                                    <?php if ($previewable && $file['storage_backend'] === 'r2' && in_array($storagePermission, ['owner', 'view', 'edit'], true)): ?><a href="api.php?action=storage-preview&id=<?= (int) $file['id'] ?>" target="_blank" rel="noopener">Preview</a><?php endif; ?>
                                                    <?php if (in_array($storagePermission, ['owner', 'edit', 'download'], true)): ?><a href="api.php?action=file-download&id=<?= (int) $file['id'] ?>">Download</a><?php endif; ?>
                                                    <?php if (in_array($storagePermission, ['owner', 'view', 'edit', 'download'], true)): ?>
                                                        <?php if (in_array($storagePermission, ['owner', 'view', 'edit'], true)): ?><button type="button" data-storage-file-action="favorite" data-file-id="<?= (int) $file['id'] ?>" data-favorite="<?= (int) ((bool) ($file['is_favorite'] ?? false)) ?>"><?= !empty($file['is_favorite']) ? 'Unfavorite' : 'Favorite' ?></button><?php endif; ?>
                                                        <?php if (in_array($storagePermission, ['owner', 'edit'], true)): ?>
                                                            <button type="button" data-storage-file-action="rename" data-file-id="<?= (int) $file['id'] ?>" data-file-name="<?= $h($file['name']) ?>">Rename</button>
                                                            <button type="button" data-storage-file-action="move" data-file-id="<?= (int) $file['id'] ?>">Move</button>
                                                            <button type="button" data-storage-file-action="share" data-file-id="<?= (int) $file['id'] ?>">Share</button>
                                                        <?php endif; ?>
                                                        <?php if ($storagePermission === 'owner'): ?>
                                                            <button type="button" data-storage-file-action="history" data-file-id="<?= (int) $file['id'] ?>">Versions</button>
                                                            <button type="button" data-storage-file-action="share-history" data-file-id="<?= (int) $file['id'] ?>">Share history</button>
                                                            <?php if ($file['storage_backend'] === 'r2'): ?><button type="button" data-storage-file-action="replace" data-file-id="<?= (int) $file['id'] ?>">New version</button><button type="button" data-storage-file-action="copy" data-file-id="<?= (int) $file['id'] ?>">Copy</button><?php endif; ?>
                                                            <button type="button" data-storage-file-action="trash" data-file-id="<?= (int) $file['id'] ?>">Trash</button>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if ($storageFiles === []): ?><tr><td colspan="5" class="empty-state">No files in this view yet.</td></tr><?php endif; ?>
                                </tbody></table>
                            </div>
                        </section>
                    <?php endif; ?>
                <?php endif; ?>
                <dialog class="app-dialog resource-dialog" id="resource-dialog">
                    <form id="resource-dialog-form" method="post" action="api.php" enctype="multipart/form-data" data-cloud-upload="<?= $storageDrives !== [] ? 'true' : 'false' ?>">
                        <div class="dialog-heading"><div><p class="eyebrow">WORKSPACE</p><h2 id="resource-dialog-title">Create item</h2></div><button class="icon-button" type="button" data-close-dialog aria-label="Close"><svg class="icon"><use href="#i-close"/></svg></button></div>
                        <input type="hidden" name="csrf_token" value="<?= $h(bizcore_csrf_token()) ?>"><input type="hidden" name="action" value="resource-create"><input type="hidden" name="resource_type" id="resource-type" value="project"><input type="hidden" name="return_to" value="<?= $h($defaultReturnTo) ?>"><input type="hidden" id="storage-upload-drive" value="<?= (int) ($storageDrive['id'] ?? $storageDrives[0]['id'] ?? 0) ?>"><input type="hidden" id="storage-upload-folder" value="<?= $currentView === 'storage' ? ($storageFolderId ?? '') : '' ?>"><input type="hidden" id="storage-upload-replace-file" value="">
                        <label id="resource-name-label">Name <input name="name" id="resource-name" maxlength="180" required></label>
                        <label id="resource-body-label" hidden>Message <textarea name="body" rows="5" maxlength="5000"></textarea></label>
                        <label id="resource-file-label" hidden>Choose or drop a supported file (maximum 5 GB)<input type="file" name="resource_file" id="resource-file" accept=".pdf,.docx,.xlsx,.csv,.txt,.png,.jpg,.jpeg,.zip"></label>
                        <div id="storage-upload-status" class="storage-upload-status" role="status" hidden><progress id="storage-upload-progress" max="100" value="0"></progress><span id="storage-upload-message"></span></div>
                        <div class="dialog-actions"><button class="button button-outline" type="button" data-close-dialog>Cancel</button><button class="button button-primary" type="submit">Create</button></div>
                    </form>
                </dialog>
                <dialog class="app-dialog resource-dialog" id="storage-folder-dialog">
                    <form id="storage-folder-form">
                        <div class="dialog-heading"><div><p class="eyebrow">CLOUD STORAGE</p><h2>New folder</h2></div><button class="icon-button" type="button" data-close-dialog aria-label="Close"><svg class="icon"><use href="#i-close"/></svg></button></div>
                        <input type="hidden" name="drive_id"><input type="hidden" name="folder_id"><label>Folder name<input name="name" maxlength="180" required></label>
                        <div class="dialog-actions"><button class="button button-outline" type="button" data-close-dialog>Cancel</button><button class="button button-primary" type="submit">Create folder</button></div>
                    </form>
                </dialog>
                <footer class="page-footer"><span>© <?= date('Y') ?> BIZCORE</span><span><span class="footer-status"></span> Connected workspace</span><span>Designed for your workday.</span></footer>
            </div>
        </main>
        <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>
    </div>
</body>
</html>
