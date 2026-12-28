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

    $addColumn('applications', 'icon_key', 'VARCHAR(40) NULL');
    $addColumn('applications', 'description', 'TEXT NULL');
    $addColumn('applications', 'category', 'VARCHAR(80) NULL');
    $addColumn('applications', 'developer', 'VARCHAR(100) NULL');
    $addColumn('applications', 'price_label', 'VARCHAR(50) NULL');
    $addColumn('applications', 'is_active', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1');
    $addColumn('application_installations', 'settings_json', $mysql ? 'TEXT NULL' : 'TEXT NOT NULL DEFAULT "{}"');
    $addColumn('workspace_documents', 'content_format', 'VARCHAR(10) NOT NULL DEFAULT "text"');
    $addColumn('workspace_documents', 'category', 'VARCHAR(100) NULL');
    $addColumn('workspace_documents', 'is_favorite', $mysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
    $addColumn('workspace_documents', 'deleted_at', $mysql ? 'DATETIME NULL' : 'TEXT NULL');

    if ($mysql) {
        $tables = [
            'CREATE TABLE IF NOT EXISTS assistant_conversations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                workspace_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(180) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_assistant_conversation_user (user_id, workspace_id, updated_at),
                CONSTRAINT fk_assistant_conversation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_assistant_conversation_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS assistant_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                conversation_id BIGINT UNSIGNED NOT NULL,
                role VARCHAR(10) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT "complete",
                feedback SMALLINT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_assistant_messages_conversation (conversation_id, id),
                CONSTRAINT fk_assistant_message_conversation FOREIGN KEY (conversation_id) REFERENCES assistant_conversations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS assistant_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                message_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                stored_name CHAR(32) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                size_bytes BIGINT UNSIGNED NOT NULL,
                extracted_text MEDIUMTEXT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_assistant_attachment_message (message_id),
                CONSTRAINT fk_assistant_attachment_message FOREIGN KEY (message_id) REFERENCES assistant_messages(id) ON DELETE CASCADE,
                CONSTRAINT fk_assistant_attachment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS assistant_usage (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                workspace_id BIGINT UNSIGNED NOT NULL,
                conversation_id BIGINT UNSIGNED NULL,
                period_start DATE NOT NULL,
                platform_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                reserved_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                input_tokens BIGINT UNSIGNED NULL,
                output_tokens BIGINT UNSIGNED NULL,
                provider_cost DECIMAL(14,8) NULL,
                status VARCHAR(12) NOT NULL,
                created_at DATETIME NOT NULL,
                completed_at DATETIME NULL,
                PRIMARY KEY (id),
                KEY idx_assistant_usage_workspace_period (workspace_id, period_start, status),
                KEY idx_assistant_usage_user_period (user_id, period_start),
                CONSTRAINT fk_assistant_usage_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_assistant_usage_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_assistant_usage_conversation FOREIGN KEY (conversation_id) REFERENCES assistant_conversations(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    } else {
        $tables = [
            'CREATE TABLE IF NOT EXISTS assistant_conversations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                workspace_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_assistant_conversation_user ON assistant_conversations (user_id, workspace_id, updated_at)',
            'CREATE TABLE IF NOT EXISTS assistant_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id INTEGER NOT NULL,
                role TEXT NOT NULL CHECK(role IN ("user", "assistant")),
                content TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "complete",
                feedback INTEGER NULL CHECK(feedback IS NULL OR feedback IN (-1, 1)),
                created_at TEXT NOT NULL,
                FOREIGN KEY(conversation_id) REFERENCES assistant_conversations(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_assistant_messages_conversation ON assistant_messages (conversation_id, id)',
            'CREATE TABLE IF NOT EXISTS assistant_attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                stored_name TEXT NOT NULL UNIQUE,
                original_name TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                size_bytes INTEGER NOT NULL,
                extracted_text TEXT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(message_id) REFERENCES assistant_messages(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_assistant_attachment_message ON assistant_attachments (message_id)',
            'CREATE TABLE IF NOT EXISTS assistant_usage (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                workspace_id INTEGER NOT NULL,
                conversation_id INTEGER NULL,
                period_start TEXT NOT NULL,
                platform_bytes INTEGER NOT NULL DEFAULT 0,
                reserved_bytes INTEGER NOT NULL DEFAULT 0,
                input_tokens INTEGER NULL,
                output_tokens INTEGER NULL,
                provider_cost NUMERIC NULL,
                status TEXT NOT NULL,
                created_at TEXT NOT NULL,
                completed_at TEXT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(conversation_id) REFERENCES assistant_conversations(id) ON DELETE SET NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_assistant_usage_workspace_period ON assistant_usage (workspace_id, period_start, status)',
            'CREATE INDEX IF NOT EXISTS idx_assistant_usage_user_period ON assistant_usage (user_id, period_start)',
        ];
    }

    foreach ($tables as $statement) {
        $database->exec($statement);
    }

    $catalog = [
        ['wordbase', 'Wordbase', 1, 'wordbase', 'A polished editor for business documents.', 'Productivity', 'BIZCORE', 'Included'],
        ['spreadsheets', 'Spreadsheets', 1, 'spreadsheets', 'Build workbooks, calculate formulas, and analyze data.', 'Productivity', 'BIZCORE', 'Included'],
        ['notes', 'Notes', 1, 'notes', 'Capture, organize, and find workspace notes.', 'Productivity', 'BIZCORE', 'Included'],
        ['calendar', 'Calendar', 1, 'calendar', 'Plan events and coordinate your schedule.', 'Productivity', 'BIZCORE', 'Included'],
        ['taskflow', 'TaskFlow', 0, 'taskflow', 'Plan projects and keep team tasks moving.', 'Project management', 'BIZCORE', 'Free'],
        ['invoicepro', 'InvoicePro', 0, 'invoicepro', 'Prepare invoices and keep payment records organized.', 'Finance', 'BIZCORE', 'Paid plan'],
        ['clienthub', 'ClientHub', 0, 'clienthub', 'Keep customer contacts and follow-ups together.', 'Sales', 'BIZCORE', 'Free'],
        ['campaignpro', 'CampaignPro', 0, 'campaignpro', 'Organize campaign ideas and marketing work.', 'Marketing', 'BIZCORE', 'Paid plan'],
        ['teamconnect', 'TeamConnect', 0, 'teamconnect', 'Keep internal team communication in one place.', 'Communication', 'BIZCORE', 'Free'],
        ['analytics360', 'Analytics360', 0, 'analytics360', 'Turn business activity into clear reports.', 'Analytics', 'BIZCORE', 'Paid plan'],
    ];
    $insert = $database->prepare(
        $mysql
            ? 'INSERT INTO applications (app_key, name, mandatory, icon_key, description, category, developer, price_label, is_active)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
               ON DUPLICATE KEY UPDATE name = VALUES(name), mandatory = VALUES(mandatory), icon_key = VALUES(icon_key),
                   description = VALUES(description), category = VALUES(category), developer = VALUES(developer), price_label = VALUES(price_label)'
            : 'INSERT INTO applications (app_key, name, mandatory, icon_key, description, category, developer, price_label, is_active)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
               ON CONFLICT(app_key) DO UPDATE SET name = excluded.name, mandatory = excluded.mandatory,
                   icon_key = excluded.icon_key, description = excluded.description, category = excluded.category,
                   developer = excluded.developer, price_label = excluded.price_label'
    );
    foreach ($catalog as $application) {
        $insert->execute($application);
    }

    $now = gmdate('Y-m-d H:i:s');
    $install = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO application_installations (workspace_id, application_id, installed_by, installed_at)
               SELECT wm.workspace_id, a.id, wm.user_id, ? FROM applications a
               JOIN workspace_members wm ON wm.role = "host" AND wm.joined_at IS NOT NULL
               WHERE a.app_key IN ("wordbase", "spreadsheets", "notes", "calendar")'
            : 'INSERT OR IGNORE INTO application_installations (workspace_id, application_id, installed_by, installed_at)
               SELECT wm.workspace_id, a.id, wm.user_id, ? FROM applications a
               JOIN workspace_members wm ON wm.role = "host" AND wm.joined_at IS NOT NULL
               WHERE a.app_key IN ("wordbase", "spreadsheets", "notes", "calendar")'
    );
    $install->execute([$now]);
};
