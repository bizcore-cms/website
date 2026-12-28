<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $mysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $addColumn = static function (string $table, string $column, string $definition) use ($database, $mysql): void {
        if ($mysql) {
            $statement = $database->query('SHOW COLUMNS FROM `' . $table . '`');
            $exists = in_array($column, $statement->fetchAll(PDO::FETCH_COLUMN), true);
        } else {
            $statement = $database->query('PRAGMA table_info("' . $table . '")');
            $exists = in_array($column, array_column($statement->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
        }
        if (!$exists) {
            $database->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
        }
    };

    foreach ([
        ['plans', 'monthly_price_minor', 'BIGINT NOT NULL DEFAULT 0'],
        ['plans', 'yearly_price_minor', 'BIGINT NULL'],
        ['plans', 'assistant_allowance_mb', 'INTEGER NOT NULL DEFAULT 10'],
        ['plans', 'storage_limit_gb', 'INTEGER NOT NULL DEFAULT 5'],
        ['plans', 'seat_limit', 'INTEGER NOT NULL DEFAULT 0'],
        ['plans', 'white_label', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ['plans', 'support_level', 'VARCHAR(30) NOT NULL DEFAULT "limited"'],
        ['plans', 'paid_apps', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ['plans', 'trial_days', 'INTEGER NOT NULL DEFAULT 0'],
        ['plans', 'stripe_product_id', 'VARCHAR(191) NULL'],
        ['plans', 'stripe_price_monthly_id', 'VARCHAR(191) NULL'],
        ['plans', 'stripe_price_yearly_id', 'VARCHAR(191) NULL'],
        ['addons', 'monthly_price_minor', 'BIGINT NOT NULL DEFAULT 0'],
        ['addons', 'yearly_price_minor', 'BIGINT NULL'],
        ['addons', 'allowance_kind', 'VARCHAR(20) NULL'],
        ['addons', 'allowance_amount', 'INTEGER NOT NULL DEFAULT 0'],
        ['addons', 'stripe_product_id', 'VARCHAR(191) NULL'],
        ['addons', 'stripe_price_monthly_id', 'VARCHAR(191) NULL'],
        ['addons', 'stripe_price_yearly_id', 'VARCHAR(191) NULL'],
        ['subscription_items', 'stripe_subscription_item_id', 'VARCHAR(191) NULL'],
        ['subscriptions', 'provider_customer_id', 'VARCHAR(191) NULL'],
        ['subscriptions', 'current_period_end', $mysql ? 'DATETIME NULL' : 'TEXT NULL'],
        ['subscriptions', 'billing_interval', 'VARCHAR(10) NULL'],
        ['subscriptions', 'cancel_at_period_end', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ['applications', 'price_minor', 'BIGINT NOT NULL DEFAULT 0'],
        ['applications', 'approved', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1'],
        ['applications', 'popularity', 'INTEGER NOT NULL DEFAULT 0'],
        ['applications', 'features_json', 'TEXT NULL'],
        ['applications', 'screenshots_json', 'TEXT NULL'],
        ['applications', 'image_url', 'VARCHAR(500) NULL'],
        ['applications', 'stripe_product_id', 'VARCHAR(191) NULL'],
        ['applications', 'stripe_price_monthly_id', 'VARCHAR(191) NULL'],
        ['applications', 'created_at', $mysql ? 'DATETIME NULL' : 'TEXT NULL'],
        ['application_requests', 'request_message', 'TEXT NULL'],
        ['application_requests', 'reviewed_at', $mysql ? 'DATETIME NULL' : 'TEXT NULL'],
        ['application_requests', 'checkout_session_id', 'VARCHAR(191) NULL'],
    ] as [$table, $column, $definition]) {
        $addColumn($table, $column, $definition);
    }

    if ($mysql) {
        $database->exec('ALTER TABLE application_requests MODIFY status VARCHAR(24) NOT NULL DEFAULT "pending"');
        $tables = [
            'CREATE TABLE IF NOT EXISTS workspace_billing_profiles (
                workspace_id BIGINT UNSIGNED NOT NULL,
                stripe_customer_id VARCHAR(191) NULL,
                default_payment_method_id VARCHAR(191) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (workspace_id),
                UNIQUE KEY uq_billing_profile_customer (stripe_customer_id),
                CONSTRAINT fk_billing_profile_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS application_subscriptions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                application_id BIGINT UNSIGNED NOT NULL,
                request_id BIGINT UNSIGNED NULL,
                stripe_subscription_id VARCHAR(191) NOT NULL,
                status VARCHAR(30) NOT NULL,
                current_period_end DATETIME NULL,
                cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_application_subscription_stripe (stripe_subscription_id),
                UNIQUE KEY uq_application_subscription_workspace_app (workspace_id, application_id),
                CONSTRAINT fk_application_subscription_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_subscription_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE RESTRICT,
                CONSTRAINT fk_application_subscription_request FOREIGN KEY (request_id) REFERENCES application_requests(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS application_reviews (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                application_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                rating TINYINT UNSIGNED NOT NULL,
                review TEXT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_application_review_user (application_id, user_id),
                KEY idx_application_reviews_app (application_id, created_at),
                CONSTRAINT fk_application_review_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_review_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS application_advertisements (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                application_id BIGINT UNSIGNED NOT NULL,
                approved TINYINT(1) NOT NULL DEFAULT 0,
                active TINYINT(1) NOT NULL DEFAULT 1,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_app_ads_rotation (approved, active, starts_at, ends_at),
                CONSTRAINT fk_app_advertisement_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS stripe_webhook_events (
                event_id VARCHAR(191) NOT NULL,
                event_type VARCHAR(100) NOT NULL,
                processing_status VARCHAR(20) NOT NULL DEFAULT "received",
                error_message TEXT NULL,
                received_at DATETIME NOT NULL,
                processed_at DATETIME NULL,
                PRIMARY KEY (event_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS billing_trial_notices (
                workspace_id BIGINT UNSIGNED NOT NULL,
                notified_at DATETIME NOT NULL,
                PRIMARY KEY (workspace_id),
                CONSTRAINT fk_trial_notice_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    } else {
        $tables = [
            'CREATE TABLE IF NOT EXISTS workspace_billing_profiles (
                workspace_id INTEGER PRIMARY KEY,
                stripe_customer_id TEXT NULL UNIQUE,
                default_payment_method_id TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            )',
            'CREATE TABLE IF NOT EXISTS application_subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                application_id INTEGER NOT NULL,
                request_id INTEGER NULL,
                stripe_subscription_id TEXT NOT NULL UNIQUE,
                status TEXT NOT NULL,
                current_period_end TEXT NULL,
                cancel_at_period_end INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(workspace_id, application_id),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(application_id) REFERENCES applications(id) ON DELETE RESTRICT,
                FOREIGN KEY(request_id) REFERENCES application_requests(id) ON DELETE SET NULL
            )',
            'CREATE TABLE IF NOT EXISTS application_reviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                application_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                rating INTEGER NOT NULL CHECK(rating BETWEEN 1 AND 5),
                review TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(application_id, user_id),
                FOREIGN KEY(application_id) REFERENCES applications(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_application_reviews_app ON application_reviews (application_id, created_at)',
            'CREATE TABLE IF NOT EXISTS application_advertisements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                application_id INTEGER NOT NULL,
                approved INTEGER NOT NULL DEFAULT 0,
                active INTEGER NOT NULL DEFAULT 1,
                starts_at TEXT NULL,
                ends_at TEXT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(application_id) REFERENCES applications(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_app_ads_rotation ON application_advertisements (approved, active, starts_at, ends_at)',
            'CREATE TABLE IF NOT EXISTS stripe_webhook_events (
                event_id TEXT PRIMARY KEY,
                event_type TEXT NOT NULL,
                processing_status TEXT NOT NULL DEFAULT "received",
                error_message TEXT NULL,
                received_at TEXT NOT NULL,
                processed_at TEXT NULL
            )',
            'CREATE TABLE IF NOT EXISTS billing_trial_notices (
                workspace_id INTEGER PRIMARY KEY,
                notified_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            )',
        ];
    }
    foreach ($tables as $statement) {
        $database->exec($statement);
    }

    $plans = [
        ['free_trial', 'Free Trial', 0, null, 10, 5, 0, 0, 'limited', 0, 30],
        ['starter', 'Starter', 999, 9999, 50, 20, 1, 0, 'limited', 1, 0],
        ['standard', 'Standard', 1999, 19999, 100, 50, 3, 0, '24_hour', 1, 0],
        ['pro', 'Pro', 2999, 29999, 150, 100, 5, 1, '24_hour', 1, 0],
        ['executive', 'Executive', 4999, 49999, 250, 250, 10, 1, '24_hour', 1, 0],
        ['corporate_pro', 'Corporate PRO', 9999, 99999, 500, 500, 25, 1, '24_hour', 1, 0],
    ];
    $planUpsert = $database->prepare(
        $mysql
            ? 'INSERT INTO plans
                 (plan_key, name, price_minor, monthly_price_minor, yearly_price_minor, assistant_allowance_mb,
                  storage_limit_gb, seat_limit, white_label, support_level, paid_apps, trial_days, active, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
               ON DUPLICATE KEY UPDATE name = VALUES(name), price_minor = VALUES(price_minor),
                 monthly_price_minor = VALUES(monthly_price_minor), yearly_price_minor = VALUES(yearly_price_minor),
                 assistant_allowance_mb = VALUES(assistant_allowance_mb), storage_limit_gb = VALUES(storage_limit_gb),
                 seat_limit = VALUES(seat_limit), white_label = VALUES(white_label), support_level = VALUES(support_level),
                 paid_apps = VALUES(paid_apps), trial_days = VALUES(trial_days), active = 1, updated_at = VALUES(updated_at)'
            : 'INSERT INTO plans
                 (plan_key, name, price_minor, monthly_price_minor, yearly_price_minor, assistant_allowance_mb,
                  storage_limit_gb, seat_limit, white_label, support_level, paid_apps, trial_days, active, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
               ON CONFLICT(plan_key) DO UPDATE SET name = excluded.name, price_minor = excluded.price_minor,
                 monthly_price_minor = excluded.monthly_price_minor, yearly_price_minor = excluded.yearly_price_minor,
                 assistant_allowance_mb = excluded.assistant_allowance_mb, storage_limit_gb = excluded.storage_limit_gb,
                 seat_limit = excluded.seat_limit, white_label = excluded.white_label, support_level = excluded.support_level,
                 paid_apps = excluded.paid_apps, trial_days = excluded.trial_days, active = 1, updated_at = excluded.updated_at'
    );
    $now = gmdate('Y-m-d H:i:s');
    foreach ($plans as [$key, $name, $monthly, $yearly, $assistant, $storage, $seats, $whiteLabel, $support, $paidApps, $trialDays]) {
        $planUpsert->execute([
            $key, $name, $monthly, $monthly, $yearly, $assistant, $storage, $seats, $whiteLabel, $support,
            $paidApps, $trialDays, $now, $now,
        ]);
    }
    $database->prepare(
        'UPDATE plans SET active = 0, updated_at = ? WHERE plan_key = "free"'
    )->execute([$now]);

    $addons = [
        ['seats_5', '5 additional team seats', 'seat', 5, 1499, 14990],
        ['seats_10', '10 additional team seats', 'seat', 10, 2499, 24990],
        ['seats_15', '15 additional team seats', 'seat', 15, 3499, 34990],
        ['seats_25', '25 additional team seats', 'seat', 25, 4999, 49990],
        ['assistant_10mb', '10 MB Assistant allowance', 'assistant_mb', 10, 199, 1990],
        ['assistant_25mb', '25 MB Assistant allowance', 'assistant_mb', 25, 399, 3990],
        ['assistant_50mb', '50 MB Assistant allowance', 'assistant_mb', 50, 699, 6990],
        ['assistant_100mb', '100 MB Assistant allowance', 'assistant_mb', 100, 1299, 12990],
        ['assistant_250mb', '250 MB Assistant allowance', 'assistant_mb', 250, 2999, 29990],
        ['storage_10gb', '10 GB storage', 'storage_gb', 10, 199, 1990],
        ['storage_25gb', '25 GB storage', 'storage_gb', 25, 399, 3990],
        ['storage_50gb', '50 GB storage', 'storage_gb', 50, 699, 6990],
        ['storage_100gb', '100 GB storage', 'storage_gb', 100, 1299, 12990],
        ['storage_250gb', '250 GB storage', 'storage_gb', 250, 2999, 29990],
    ];
    $addonUpsert = $database->prepare(
        $mysql
            ? 'INSERT INTO addons (addon_key, name, description, price_minor, monthly_price_minor, yearly_price_minor,
                   allowance_kind, allowance_amount, active, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
               ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), price_minor = VALUES(price_minor),
                   monthly_price_minor = VALUES(monthly_price_minor), yearly_price_minor = VALUES(yearly_price_minor),
                   allowance_kind = VALUES(allowance_kind), allowance_amount = VALUES(allowance_amount), active = 1, updated_at = VALUES(updated_at)'
            : 'INSERT INTO addons (addon_key, name, description, price_minor, monthly_price_minor, yearly_price_minor,
                   allowance_kind, allowance_amount, active, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
               ON CONFLICT(addon_key) DO UPDATE SET name = excluded.name, description = excluded.description,
                   price_minor = excluded.price_minor, monthly_price_minor = excluded.monthly_price_minor,
                   yearly_price_minor = excluded.yearly_price_minor, allowance_kind = excluded.allowance_kind,
                   allowance_amount = excluded.allowance_amount, active = 1, updated_at = excluded.updated_at'
    );
    foreach ($addons as [$key, $name, $kind, $amount, $monthly, $yearly]) {
        $addonUpsert->execute([$key, $name, $name, $monthly, $monthly, $yearly, $kind, $amount, $now, $now]);
    }

    $applicationUpdates = [
        ['taskflow', 'TaskFlow', 'Productivity', 0, 20, 'Plan projects and keep team tasks moving.', ['Project lists', 'Team task assignments', 'Progress tracking']],
        ['invoicepro', 'InvoicePro', 'Finance', 499, 15, 'Prepare invoices and keep payment records organized.', ['Invoice templates', 'Payment tracking', 'Client billing history']],
        ['clienthub', 'ClientHub', 'Business', 999, 25, 'Keep customer contacts and follow-ups together.', ['Contact management', 'Follow-up reminders', 'Customer history']],
        ['campaignpro', 'CampaignPro', 'Business', 1299, 12, 'Organize campaign ideas and marketing work.', ['Campaign planning', 'Content calendar', 'Performance notes']],
        ['teamconnect', 'TeamConnect', 'Communication', 1499, 18, 'Keep internal team communication in one place.', ['Team discussions', 'Announcements', 'Shared updates']],
        ['analytics360', 'Analytics360', 'Utilities', 1999, 10, 'Turn business activity into clear reports.', ['Business metrics', 'Trend summaries', 'Exportable reports']],
    ];
    $appUpdate = $database->prepare(
        'UPDATE applications SET name = ?, category = ?, price_minor = ?, price_label = ?, description = ?,
             developer = "BIZCORE Demo", approved = 1, popularity = ?, features_json = ?, created_at = COALESCE(created_at, ?)
         WHERE app_key = ? AND mandatory = 0'
    );
    foreach ($applicationUpdates as [$key, $name, $category, $price, $popularity, $description, $features]) {
        $priceLabel = $price === 0 ? 'Free' : '$' . number_format($price / 100, 2) . ' / month';
        $appUpdate->execute([
            $name, $category, $price, $priceLabel, $description, $popularity,
            json_encode($features, JSON_THROW_ON_ERROR), $now, $key,
        ]);
    }
    $database->prepare('UPDATE applications SET approved = 1 WHERE mandatory = 1')->execute();

    $adInsert = $database->prepare(
        $mysql
            ? 'INSERT INTO application_advertisements (application_id, approved, active, created_at)
               SELECT id, 1, 1, ? FROM applications
               WHERE app_key IN ("taskflow", "invoicepro", "clienthub", "teamconnect")
                 AND NOT EXISTS (SELECT 1 FROM application_advertisements ad WHERE ad.application_id = applications.id)'
            : 'INSERT INTO application_advertisements (application_id, approved, active, created_at)
               SELECT id, 1, 1, ? FROM applications
               WHERE app_key IN ("taskflow", "invoicepro", "clienthub", "teamconnect")
                 AND NOT EXISTS (SELECT 1 FROM application_advertisements ad WHERE ad.application_id = applications.id)'
    );
    $adInsert->execute([$now]);

    $database->prepare(
        'UPDATE application_requests SET request_message = COALESCE(request_message, "") WHERE request_message IS NULL'
    )->execute();
};
