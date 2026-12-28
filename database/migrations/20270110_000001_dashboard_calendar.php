<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $mysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $tables = $mysql
        ? [
            'CREATE TABLE IF NOT EXISTS calendars (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(120) NOT NULL,
                calendar_type VARCHAR(20) NOT NULL,
                member_permission VARCHAR(10) NOT NULL DEFAULT "view",
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_calendars_workspace (workspace_id),
                CONSTRAINT fk_calendars_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_calendars_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS calendar_permissions (
                calendar_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                permission VARCHAR(10) NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (calendar_id, user_id),
                KEY idx_calendar_permissions_user (user_id),
                CONSTRAINT fk_calendar_permissions_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE,
                CONSTRAINT fk_calendar_permissions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS calendar_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                calendar_id BIGINT UNSIGNED NOT NULL,
                created_by BIGINT UNSIGNED NOT NULL,
                title VARCHAR(180) NOT NULL,
                description TEXT NULL,
                starts_at_utc DATETIME NOT NULL,
                ends_at_utc DATETIME NOT NULL,
                time_zone VARCHAR(64) NOT NULL,
                all_day TINYINT(1) NOT NULL DEFAULT 0,
                location VARCHAR(255) NULL,
                meeting_url VARCHAR(2048) NULL,
                color VARCHAR(7) NOT NULL DEFAULT "#397CC5",
                visibility VARCHAR(10) NOT NULL DEFAULT "default",
                recurrence_rule VARCHAR(10) NULL,
                recurrence_until_utc DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_calendar_events_range (calendar_id, starts_at_utc, ends_at_utc),
                KEY idx_calendar_events_creator (created_by),
                CONSTRAINT fk_calendar_events_calendar FOREIGN KEY (calendar_id) REFERENCES calendars(id) ON DELETE CASCADE,
                CONSTRAINT fk_calendar_events_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS event_attendees (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                attendee_email VARCHAR(255) NOT NULL,
                response_status VARCHAR(12) NOT NULL DEFAULT "pending",
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_event_attendee_email (event_id, attendee_email),
                KEY idx_event_attendees_user (user_id),
                CONSTRAINT fk_event_attendees_event FOREIGN KEY (event_id) REFERENCES calendar_events(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_attendees_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS event_reminders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id BIGINT UNSIGNED NOT NULL,
                minutes_before INT UNSIGNED NOT NULL,
                sent_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_event_reminder (event_id, minutes_before),
                KEY idx_event_reminders_pending (sent_at),
                CONSTRAINT fk_event_reminders_event FOREIGN KEY (event_id) REFERENCES calendar_events(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS event_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id BIGINT UNSIGNED NOT NULL,
                uploaded_by BIGINT UNSIGNED NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                stored_name CHAR(32) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                size_bytes BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_event_attachments_event (event_id),
                CONSTRAINT fk_event_attachments_event FOREIGN KEY (event_id) REFERENCES calendar_events(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_attachments_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS files (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                folder_id BIGINT UNSIGNED NULL,
                name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(120) NOT NULL DEFAULT "application/octet-stream",
                size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                storage_path VARCHAR(255) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                PRIMARY KEY (id),
                KEY idx_files_workspace (workspace_id, deleted_at, updated_at),
                CONSTRAINT fk_files_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_files_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS folders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                parent_folder_id BIGINT UNSIGNED NULL,
                name VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_folders_workspace (workspace_id, parent_folder_id),
                CONSTRAINT fk_folders_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_folders_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_folders_parent FOREIGN KEY (parent_folder_id) REFERENCES folders(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS applications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                app_key VARCHAR(50) NOT NULL,
                name VARCHAR(100) NOT NULL,
                mandatory TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY uq_applications_key (app_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS application_installations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                application_id BIGINT UNSIGNED NOT NULL,
                installed_by BIGINT UNSIGNED NOT NULL,
                installed_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_application_installation (workspace_id, application_id),
                CONSTRAINT fk_application_installations_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_installations_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_installations_user FOREIGN KEY (installed_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS application_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                application_id BIGINT UNSIGNED NOT NULL,
                requested_by BIGINT UNSIGNED NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT "pending",
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_application_requests_workspace (workspace_id, status),
                CONSTRAINT fk_application_requests_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_requests_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE,
                CONSTRAINT fk_application_requests_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_projects (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(160) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_workspace_projects (workspace_id, updated_at),
                CONSTRAINT fk_workspace_projects_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_workspace_projects_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_documents (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                document_type VARCHAR(20) NOT NULL,
                title VARCHAR(180) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_workspace_documents (workspace_id, document_type, updated_at),
                CONSTRAINT fk_workspace_documents_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_workspace_documents_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                sender_user_id BIGINT UNSIGNED NOT NULL,
                subject VARCHAR(180) NOT NULL,
                body TEXT NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_workspace_messages (workspace_id, created_at),
                CONSTRAINT fk_workspace_messages_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_workspace_messages_sender FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS notification_preferences (
                user_id BIGINT UNSIGNED NOT NULL,
                category VARCHAR(30) NOT NULL,
                in_app_enabled TINYINT(1) NOT NULL DEFAULT 1,
                email_enabled TINYINT(1) NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (user_id, category),
                CONSTRAINT fk_notification_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'ALTER TABLE user_preferences ADD COLUMN time_zone VARCHAR(64) NOT NULL DEFAULT "UTC"',
        ]
        : [
            'CREATE TABLE IF NOT EXISTS calendars (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NULL,
                owner_user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                calendar_type TEXT NOT NULL,
                member_permission TEXT NOT NULL DEFAULT "view",
                created_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_calendars_workspace ON calendars(workspace_id)',
            'CREATE TABLE IF NOT EXISTS calendar_permissions (
                calendar_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                permission TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY(calendar_id, user_id),
                FOREIGN KEY(calendar_id) REFERENCES calendars(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_calendar_permissions_user ON calendar_permissions(user_id)',
            'CREATE TABLE IF NOT EXISTS calendar_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                calendar_id INTEGER NOT NULL,
                created_by INTEGER NOT NULL,
                title TEXT NOT NULL,
                description TEXT NULL,
                starts_at_utc TEXT NOT NULL,
                ends_at_utc TEXT NOT NULL,
                time_zone TEXT NOT NULL,
                all_day INTEGER NOT NULL DEFAULT 0,
                location TEXT NULL,
                meeting_url TEXT NULL,
                color TEXT NOT NULL DEFAULT "#397CC5",
                visibility TEXT NOT NULL DEFAULT "default",
                recurrence_rule TEXT NULL,
                recurrence_until_utc TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(calendar_id) REFERENCES calendars(id) ON DELETE CASCADE,
                FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_calendar_events_range ON calendar_events(calendar_id, starts_at_utc, ends_at_utc)',
            'CREATE TABLE IF NOT EXISTS event_attendees (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                user_id INTEGER NULL,
                attendee_email TEXT NOT NULL,
                response_status TEXT NOT NULL DEFAULT "pending",
                created_at TEXT NOT NULL,
                UNIQUE(event_id, attendee_email),
                FOREIGN KEY(event_id) REFERENCES calendar_events(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
            )',
            'CREATE TABLE IF NOT EXISTS event_reminders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                minutes_before INTEGER NOT NULL,
                sent_at TEXT NULL,
                created_at TEXT NOT NULL,
                UNIQUE(event_id, minutes_before),
                FOREIGN KEY(event_id) REFERENCES calendar_events(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_event_reminders_pending ON event_reminders(sent_at)',
            'CREATE TABLE IF NOT EXISTS event_attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                uploaded_by INTEGER NOT NULL,
                original_name TEXT NOT NULL,
                stored_name TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                size_bytes INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(event_id) REFERENCES calendar_events(id) ON DELETE CASCADE,
                FOREIGN KEY(uploaded_by) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE TABLE IF NOT EXISTS files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                owner_user_id INTEGER NOT NULL,
                folder_id INTEGER NULL,
                name TEXT NOT NULL,
                mime_type TEXT NOT NULL DEFAULT "application/octet-stream",
                size_bytes INTEGER NOT NULL DEFAULT 0,
                storage_path TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                deleted_at TEXT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_files_workspace ON files(workspace_id, deleted_at, updated_at)',
            'CREATE TABLE IF NOT EXISTS folders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                owner_user_id INTEGER NOT NULL,
                parent_folder_id INTEGER NULL,
                name TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(parent_folder_id) REFERENCES folders(id) ON DELETE SET NULL
            )',
            'CREATE TABLE IF NOT EXISTS applications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                app_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                mandatory INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE TABLE IF NOT EXISTS application_installations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                application_id INTEGER NOT NULL,
                installed_by INTEGER NOT NULL,
                installed_at TEXT NOT NULL,
                UNIQUE(workspace_id, application_id),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(application_id) REFERENCES applications(id) ON DELETE CASCADE,
                FOREIGN KEY(installed_by) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE TABLE IF NOT EXISTS application_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                application_id INTEGER NOT NULL,
                requested_by INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(application_id) REFERENCES applications(id) ON DELETE CASCADE,
                FOREIGN KEY(requested_by) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_application_requests_workspace ON application_requests(workspace_id, status)',
            'CREATE TABLE IF NOT EXISTS workspace_projects (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                owner_user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_workspace_projects ON workspace_projects(workspace_id, updated_at)',
            'CREATE TABLE IF NOT EXISTS workspace_documents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                owner_user_id INTEGER NOT NULL,
                document_type TEXT NOT NULL,
                title TEXT NOT NULL,
                content TEXT NOT NULL DEFAULT "",
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_workspace_documents ON workspace_documents(workspace_id, document_type, updated_at)',
            'CREATE TABLE IF NOT EXISTS workspace_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                sender_user_id INTEGER NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(sender_user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_workspace_messages ON workspace_messages(workspace_id, created_at)',
            'CREATE TABLE IF NOT EXISTS notification_preferences (
                user_id INTEGER NOT NULL,
                category TEXT NOT NULL,
                in_app_enabled INTEGER NOT NULL DEFAULT 1,
                email_enabled INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL,
                PRIMARY KEY(user_id, category),
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'ALTER TABLE user_preferences ADD COLUMN time_zone TEXT NOT NULL DEFAULT "UTC"',
        ];

    foreach ($tables as $statement) {
        $database->exec($statement);
    }

    $now = gmdate('Y-m-d H:i:s');
    $appInsert = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO applications (app_key, name, mandatory) VALUES (?, ?, 1)'
            : 'INSERT OR IGNORE INTO applications (app_key, name, mandatory) VALUES (?, ?, 1)'
    );
    foreach ([['wordbase', 'Wordbase'], ['spreadsheets', 'Spreadsheets'], ['notes', 'Notes'], ['calendar', 'Calendar']] as $app) {
        $appInsert->execute($app);
    }

    $hostRoleId = $database->query("SELECT id FROM roles WHERE role_key = 'host'")->fetchColumn();
    $permissionInsert = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO permissions (permission_key, description) VALUES (?, ?)'
            : 'INSERT OR IGNORE INTO permissions (permission_key, description) VALUES (?, ?)'
    );
    $permissionInsert->execute(['calendar.share', 'Create and manage shared team calendars.']);
    if ($hostRoleId !== false) {
        $permissionId = $database->query("SELECT id FROM permissions WHERE permission_key = 'calendar.share'")->fetchColumn();
        $database->prepare(
            $mysql
                ? 'INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)'
                : 'INSERT OR IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)'
        )->execute([(int) $hostRoleId, (int) $permissionId]);
    }

    $users = $database->query('SELECT id, active_workspace_id FROM users')->fetchAll(PDO::FETCH_ASSOC);
    $calendarInsert = $database->prepare('INSERT INTO calendars (workspace_id, owner_user_id, name, calendar_type, created_at) VALUES (?, ?, ?, "personal", ?)');
    $calendarPermissionInsert = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO calendar_permissions (calendar_id, user_id, permission, updated_at) VALUES (?, ?, "manage", ?)'
            : 'INSERT OR IGNORE INTO calendar_permissions (calendar_id, user_id, permission, updated_at) VALUES (?, ?, "manage", ?)'
    );
    $existingCalendar = $database->prepare('SELECT id FROM calendars WHERE owner_user_id = ? AND calendar_type = "personal" LIMIT 1');
    $installInsert = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO application_installations (workspace_id, application_id, installed_by, installed_at) VALUES (?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO application_installations (workspace_id, application_id, installed_by, installed_at) VALUES (?, ?, ?, ?)'
    );
    $applications = $database->query('SELECT id FROM applications WHERE mandatory = 1')->fetchAll(PDO::FETCH_COLUMN);
    $preferenceInsert = $database->prepare(
        $mysql
            ? 'INSERT IGNORE INTO notification_preferences (user_id, category, updated_at) VALUES (?, ?, ?)'
            : 'INSERT OR IGNORE INTO notification_preferences (user_id, category, updated_at) VALUES (?, ?, ?)'
    );
    foreach ($users as $user) {
        $userId = (int) $user['id'];
        $workspaceId = $user['active_workspace_id'] === null ? null : (int) $user['active_workspace_id'];
        $existingCalendar->execute([$userId]);
        $calendarId = $existingCalendar->fetchColumn();
        if ($calendarId === false) {
            $calendarInsert->execute([$workspaceId, $userId, 'Personal', $now]);
            $calendarId = (int) $database->lastInsertId();
        }
        $calendarPermissionInsert->execute([(int) $calendarId, $userId, $now]);
        if ($workspaceId !== null) {
            foreach ($applications as $applicationId) {
                $installInsert->execute([$workspaceId, (int) $applicationId, $userId, $now]);
            }
        }
        foreach (['calendar', 'workspace', 'billing', 'support'] as $category) {
            $preferenceInsert->execute([$userId, $category, $now]);
        }
    }
};
