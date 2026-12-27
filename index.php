<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/onboarding.php';
bizcore_start_session();

$currentUser = bizcore_current_user();
$showDashboard = $currentUser && (($_GET['view'] ?? '') === 'dashboard');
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

if (($_GET['action'] ?? '') === 'verify-email') {
    header('Location: account.php?' . $_SERVER['QUERY_STRING']);
    exit;
}
if (($_GET['action'] ?? '') === 'logout') {
    bizcore_logout();
    header('Location: account.php?action=login');
    exit;
}

$today = date('l, F j, Y');
$eventOne = strtotime('+1 day');
$eventTwo = strtotime('+2 days');
$eventThree = strtotime('+5 days');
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
    <link rel="stylesheet" href="assets/css/app.css?v=20261227-onboarding">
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
    <title>Dashboard — BIZCORE</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261227-onboarding">
    <script src="assets/js/app.js?v=20261227" defer></script>
</head>
<body>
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
                <button class="nav-item is-active" type="button" data-section="Dashboard" aria-current="page"><svg class="icon"><use href="#i-grid"/></svg><span>Dashboard</span></button>
                <button class="nav-item" type="button" data-section="Assistant" aria-controls="assistant-drawer" aria-expanded="false"><svg class="icon"><use href="#i-spark"/></svg><span>Assistant</span><span class="nav-new">NEW</span></button>
                <button class="nav-item" type="button" data-section="Calendar"><svg class="icon"><use href="#i-calendar"/></svg><span>Calendar</span></button>
                <button class="nav-item" type="button" data-section="Apps"><svg class="icon"><use href="#i-apps"/></svg><span>Apps</span></button>
                <button class="nav-item" type="button" data-section="AppZone"><svg class="icon"><use href="#i-store"/></svg><span>AppZone</span></button>
                <button class="nav-item" type="button" data-section="Storage"><svg class="icon"><use href="#i-folder"/></svg><span>Storage</span></button>
            </nav>

            <button class="upgrade-card" type="button" data-action="upgrade">
                <span class="upgrade-orb">✦</span>
                <span><strong>Make room to grow</strong><small>Explore BIZCORE plans</small></span>
                <svg class="icon"><use href="#i-arrow-up-right"/></svg>
            </button>

            <div class="sidebar-bottom">
                <div class="nav-caption">SUPPORT</div>
                <button class="nav-item" type="button" data-action="help"><svg class="icon"><use href="#i-circle-help"/></svg><span>Help center</span></button>
                <button class="nav-item" type="button" data-action="support"><svg class="icon"><use href="#i-message"/></svg><span>Contact support</span></button>
                <div class="sidebar-profile">
                    <span class="profile-avatar"><?= $profileAvatarContent ?></span>
                    <span class="profile-name"><strong><?= $currentUser ? htmlspecialchars(trim($currentUser['first_name'] . ' ' . $currentUser['last_name']), ENT_QUOTES, 'UTF-8') : 'Guest preview' ?></strong><small><?= $currentUser ? htmlspecialchars(ucwords(str_replace('_', ' ', $currentUser['primary_role'])), ENT_QUOTES, 'UTF-8') : 'No account connected' ?></small></span>
                    <button class="icon-button profile-menu" type="button" aria-label="Profile options" data-action="profile"><svg class="icon"><use href="#i-more"/></svg></button>
                </div>
            </div>
        </aside>

        <aside class="assistant-drawer" id="assistant-drawer" aria-label="Assistant projects" hidden>
            <div class="assistant-drawer-heading">
                <div><span class="assistant-drawer-kicker">BIZCORE</span><h2>Assistant</h2></div>
                <button class="icon-button assistant-close" type="button" aria-label="Close Assistant projects" data-close-assistant><svg class="icon"><use href="#i-close"/></svg></button>
            </div>
            <button class="new-project-button" type="button" data-action="new-project"><svg class="icon"><use href="#i-plus"/></svg><span>New Project</span><kbd>⌘ N</kbd></button>
            <div class="project-divider"></div>
            <div class="project-list-heading"><span>YOUR PROJECTS</span><span class="sample-label">SAMPLE</span></div>
            <nav class="project-list" aria-label="Your projects">
                <button class="project-item is-selected" type="button" data-project="Website refresh" aria-current="page">
                    <span class="project-name"><svg class="icon"><use href="#i-chat"/></svg><strong>Website refresh</strong></span>
                    <span class="project-tokens"><span>1,840 used</span><span>8,160 left</span></span>
                    <span class="token-meter" role="meter" aria-label="Website refresh sample token usage" aria-valuemin="0" aria-valuemax="10000" aria-valuenow="1840"><span style="width:18.4%"></span></span>
                </button>
                <button class="project-item" type="button" data-project="Q3 marketing plan">
                    <span class="project-name"><svg class="icon"><use href="#i-chat"/></svg><strong>Q3 marketing plan</strong></span>
                    <span class="project-tokens"><span>4,250 used</span><span>5,750 left</span></span>
                    <span class="token-meter" role="meter" aria-label="Q3 marketing plan sample token usage" aria-valuemin="0" aria-valuemax="10000" aria-valuenow="4250"><span style="width:42.5%"></span></span>
                </button>
                <button class="project-item" type="button" data-project="Product launch ideas">
                    <span class="project-name"><svg class="icon"><use href="#i-chat"/></svg><strong>Product launch ideas</strong></span>
                    <span class="project-tokens"><span>6,900 used</span><span>3,100 left</span></span>
                    <span class="token-meter" role="meter" aria-label="Product launch ideas sample token usage" aria-valuemin="0" aria-valuemax="10000" aria-valuenow="6900"><span style="width:69%"></span></span>
                </button>
            </nav>
            <p class="assistant-plan-note">Token usage is sample data. Your allowance will depend on your plan.</p>
        </aside>

        <main class="main-content">
            <header class="topbar">
                <button class="icon-button menu-button" type="button" aria-label="Open navigation menu" aria-expanded="false" aria-controls="sidebar" data-open-menu><svg class="icon"><use href="#i-menu"/></svg></button>
                <div class="breadcrumbs"><span>BIZCORE</span><svg class="icon"><use href="#i-chevron"/></svg><strong>Dashboard</strong></div>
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
                            <svg class="icon"><use href="#i-bell"/></svg><span class="notification-dot"></span>
                        </button>
                        <div class="notification-popover" id="notification-popover" hidden>
                            <strong>You’re all caught up</strong>
                            <p>New workspace notifications will show up here.</p>
                        </div>
                    </div>
                    <button class="top-profile" type="button" data-action="profile" aria-label="<?= $currentUser ? htmlspecialchars(trim($currentUser['first_name'] . ' ' . $currentUser['last_name']) . ' profile', ENT_QUOTES, 'UTF-8') : 'Guest preview profile' ?>">
                        <span class="profile-avatar"><?= $profileAvatarContent ?></span><svg class="icon"><use href="#i-chevron-down"/></svg>
                    </button>
                </div>
            </header>

            <div class="page-content">
                <?php if ($currentUser): ?>
                    <div class="preview-notice"><span class="notice-dot"></span><strong><?= htmlspecialchars($currentUser['username'], ENT_QUOTES, 'UTF-8') ?></strong><span>Account: <?= htmlspecialchars((string) ($onboardingProfile['company_name'] ?? 'BIZCORE'), ENT_QUOTES, 'UTF-8') ?>. Workspace data is isolated by account.</span></div>
                <?php else: ?>
                    <div class="preview-notice"><span class="notice-dot"></span><strong>Preview mode</strong><span>You’re exploring sample workspace data.</span><a class="notice-auth" href="account.php?action=register">Create account</a><a class="notice-auth" href="account.php?action=login">Sign in</a></div>
                <?php endif; ?>

                <section class="welcome-row">
                    <div>
                        <p class="eyebrow"><?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?></p>
                        <h1>Good morning, <?= $currentUser ? htmlspecialchars($currentUser['first_name'], ENT_QUOTES, 'UTF-8') : 'Jordan' ?> <span class="wave">✦</span></h1>
                        <p class="welcome-subtitle">Here’s what’s happening across your workspace.</p>
                    </div>
                    <button class="button button-primary" type="button" data-action="create"><svg class="icon"><use href="#i-plus"/></svg><span>New</span><svg class="icon button-caret"><use href="#i-chevron-down"/></svg></button>
                </section>

                <section class="stats-grid" aria-label="Workspace overview">
                    <article class="stat-card">
                        <div class="stat-heading"><span>Storage used</span><span class="stat-icon storage-icon"><svg class="icon"><use href="#i-folder"/></svg></span></div>
                        <div class="stat-value">2.4 <span>GB</span></div>
                        <div class="storage-meter"><span></span></div>
                        <div class="stat-foot"><span>of 5 GB used</span><span>48%</span></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Total files</span><span class="stat-icon files-icon"><svg class="icon"><use href="#i-file"/></svg></span></div>
                        <div class="stat-value">128</div>
                        <div class="stat-foot stat-caption"><span>Across your workspace</span><span class="trend"><svg class="icon"><use href="#i-arrow-up-right"/></svg> 12 this week</span></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Upcoming events</span><span class="stat-icon events-icon"><svg class="icon"><use href="#i-calendar"/></svg></span></div>
                        <div class="stat-value">4</div>
                        <div class="stat-foot stat-caption"><span>Next 7 days</span><span class="stat-link" data-action="calendar">View calendar <svg class="icon"><use href="#i-chevron"/></svg></span></div>
                    </article>
                    <article class="stat-card">
                        <div class="stat-heading"><span>Installed apps</span><span class="stat-icon apps-icon"><svg class="icon"><use href="#i-apps"/></svg></span></div>
                        <div class="stat-value">3</div>
                        <div class="stat-foot stat-caption"><span>Ready in your workspace</span><span class="app-mini-icons"><i>W</i><i>S</i><i>N</i></span></div>
                    </article>
                </section>

                <section class="quick-access-section">
                    <div class="section-heading">
                        <div><h2>Quick access</h2><p>Pick up where you left off</p></div>
                        <button class="text-button" type="button" data-section="Apps">View all apps <svg class="icon"><use href="#i-chevron"/></svg></button>
                    </div>
                    <div class="quick-access-grid">
                        <button class="quick-app" type="button" data-app="Wordbase">
                            <span class="app-icon wordbase">W</span><span class="quick-app-copy"><strong>Wordbase</strong><small>Documents</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </button>
                        <button class="quick-app" type="button" data-app="Spreadsheets">
                            <span class="app-icon spreadsheets"><svg class="icon"><use href="#i-sheet"/></svg></span><span class="quick-app-copy"><strong>Spreadsheets</strong><small>Data &amp; analysis</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </button>
                        <button class="quick-app" type="button" data-app="Notes">
                            <span class="app-icon notes"><svg class="icon"><use href="#i-file"/></svg></span><span class="quick-app-copy"><strong>Notes</strong><small>Ideas &amp; lists</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </button>
                        <button class="quick-app assistant-app" type="button" data-app="Assistant">
                            <span class="app-icon assistant"><svg class="icon"><use href="#i-spark"/></svg></span><span class="quick-app-copy"><strong>Assistant</strong><small>AI workspace helper</small></span><svg class="icon quick-arrow"><use href="#i-arrow-up-right"/></svg>
                        </button>
                    </div>
                </section>

                <section class="promo-banner">
                    <div class="promo-art" aria-hidden="true"><span class="promo-orbit orbit-one"></span><span class="promo-orbit orbit-two"></span><span class="promo-spark">✦</span><span class="promo-dot"></span></div>
                    <div class="promo-copy"><span class="promo-kicker">DISCOVER APPZONE</span><h2>A better way to work starts here.</h2><p>Find thoughtful tools to make your team’s day a little easier.</p></div>
                    <button class="button button-light" type="button" data-section="AppZone">Explore apps <svg class="icon"><use href="#i-arrow-up-right"/></svg></button>
                </section>

                <div class="dashboard-columns">
                    <section class="panel recent-panel">
                        <div class="panel-heading"><div><h2>Recent files</h2><p>Your latest workspace activity</p></div><button class="text-button" type="button" data-section="Storage">View all <svg class="icon"><use href="#i-chevron"/></svg></button></div>
                        <div class="file-table-wrap">
                            <table class="file-table">
                                <thead><tr><th>Name</th><th>Modified</th><th>Size</th><th><span class="sr-only">Actions</span></th></tr></thead>
                                <tbody id="file-list">
                                    <tr data-searchable="q3 marketing strategy docx wordbase"><td><span class="file-cell"><span class="file-type doc-type"><svg class="icon"><use href="#i-file"/></svg></span><span><strong>Q3 Marketing Strategy</strong><small>Wordbase document</small></span></span></td><td>Today, 9:42 AM</td><td>2.4 MB</td><td><button class="icon-button row-more" type="button" aria-label="More options for Q3 Marketing Strategy" data-action="file-options"><svg class="icon"><use href="#i-more"/></svg></button></td></tr>
                                    <tr data-searchable="brand assets collection zip image"><td><span class="file-cell"><span class="file-type image-type"><svg class="icon"><use href="#i-image"/></svg></span><span><strong>Brand Assets Collection</strong><small>Image folder</small></span></span></td><td>Yesterday</td><td>48.2 MB</td><td><button class="icon-button row-more" type="button" aria-label="More options for Brand Assets Collection" data-action="file-options"><svg class="icon"><use href="#i-more"/></svg></button></td></tr>
                                    <tr data-searchable="product roadmap 2025 xlsx spreadsheet"><td><span class="file-cell"><span class="file-type sheet-type"><svg class="icon"><use href="#i-sheet"/></svg></span><span><strong>Product Roadmap 2025</strong><small>Spreadsheet</small></span></span></td><td>Yesterday</td><td>1.8 MB</td><td><button class="icon-button row-more" type="button" aria-label="More options for Product Roadmap 2025" data-action="file-options"><svg class="icon"><use href="#i-more"/></svg></button></td></tr>
                                    <tr data-searchable="website wireframes v2 pdf slides"><td><span class="file-cell"><span class="file-type slides-type"><svg class="icon"><use href="#i-slides"/></svg></span><span><strong>Website Wireframes v2</strong><small>Presentation</small></span></span></td><td>Jun 12, 2025</td><td>6.1 MB</td><td><button class="icon-button row-more" type="button" aria-label="More options for Website Wireframes v2" data-action="file-options"><svg class="icon"><use href="#i-more"/></svg></button></td></tr>
                                </tbody>
                            </table>
                            <p class="empty-search" id="empty-search" hidden>No matching files in this preview.</p>
                        </div>
                    </section>

                    <section class="panel events-panel">
                        <div class="panel-heading"><div><h2>Upcoming events</h2><p>The next few days</p></div><button class="icon-button calendar-shortcut" type="button" aria-label="Open calendar" data-action="calendar"><svg class="icon"><use href="#i-calendar"/></svg></button></div>
                        <div class="event-list">
                            <article class="event-item"><div class="event-date"><span><?= strtoupper(date('M', $eventOne)) ?></span><strong><?= date('j', $eventOne) ?></strong></div><div class="event-details"><strong>Design team sync</strong><span><svg class="icon"><use href="#i-clock"/></svg> 10:00 – 10:30 AM</span><span><svg class="icon"><use href="#i-map-pin"/></svg> Google Meet</span></div><span class="event-marker marker-blue"></span></article>
                            <article class="event-item"><div class="event-date"><span><?= strtoupper(date('M', $eventTwo)) ?></span><strong><?= date('j', $eventTwo) ?></strong></div><div class="event-details"><strong>Product roadmap review</strong><span><svg class="icon"><use href="#i-clock"/></svg> 1:00 – 2:00 PM</span><span><svg class="icon"><use href="#i-map-pin"/></svg> Conference room A</span></div><span class="event-marker marker-orange"></span></article>
                            <article class="event-item"><div class="event-date"><span><?= strtoupper(date('M', $eventThree)) ?></span><strong><?= date('j', $eventThree) ?></strong></div><div class="event-details"><strong>Client kickoff: Northstar</strong><span><svg class="icon"><use href="#i-clock"/></svg> 11:30 AM – 12:00 PM</span><span><svg class="icon"><use href="#i-map-pin"/></svg> Google Meet</span></div><span class="event-marker marker-purple"></span></article>
                        </div>
                        <button class="events-footer" type="button" data-action="calendar">Open calendar <svg class="icon"><use href="#i-arrow-up-right"/></svg></button>
                    </section>
                </div>
                <footer class="page-footer"><span>© <?= date('Y') ?> BIZCORE</span><span><span class="footer-status"></span> Preview environment</span><span>Designed for your workday.</span></footer>
            </div>
        </main>
        <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>
    </div>
</body>
</html>
