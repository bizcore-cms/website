<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

bizcore_start_session();
$administrator = bizcore_current_user();
if (!$administrator || (int) ($administrator['id'] ?? -1) !== 0 || ($administrator['primary_role'] ?? '') !== 'admin') {
    header('Location: account.php?action=login');
    exit;
}

$database = bizcore_database();
$userCount = (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn();
$workspaceCount = (int) $database->query('SELECT COUNT(*) FROM workspaces')->fetchColumn();
$subscriptionCount = (int) $database->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn();
$administratorName = htmlspecialchars((string) $administrator['first_name'], ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#303236">
    <title>Administration — BIZCORE</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261228-foundation">
</head>
<body>
    <main class="admin-foundation">
        <header class="admin-foundation-header">
            <a class="landing-brand" href="?view=dashboard" aria-label="BIZCORE dashboard"><span>BIZ</span><strong>CORE</strong></a>
            <div>
                <span>Signed in as <?= $administratorName ?></span>
                <form method="post" action="account.php?action=logout">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <button class="admin-sign-out" type="submit">Sign out</button>
                </form>
            </div>
        </header>
        <section>
            <p class="eyebrow">PROTECTED ADMINISTRATION</p>
            <h1>BIZCORE system overview</h1>
            <p class="admin-foundation-note">Foundation portal. Management tools will be added in the Administration phase.</p>
            <div class="admin-foundation-stats">
                <article><span>Registered users</span><strong><?= $userCount ?></strong></article>
                <article><span>Workspaces</span><strong><?= $workspaceCount ?></strong></article>
                <article><span>Subscriptions</span><strong><?= $subscriptionCount ?></strong></article>
            </div>
        </section>
    </main>
</body>
</html>
