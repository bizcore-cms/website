<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $driver = $database->getAttribute(PDO::ATTR_DRIVER_NAME);
    $columnExists = static function (string $table, string $column) use ($database, $driver): bool {
        if ($driver === 'mysql') {
            $statement = $database->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $statement->execute([$table, $column]);
            return (int) $statement->fetchColumn() > 0;
        }
        $columns = $database->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $existingColumn) {
            if (($existingColumn['name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    };
    $addColumn = static function (string $table, string $column, string $definition) use ($database, $columnExists): void {
        if (!$columnExists($table, $column)) {
            $database->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
        }
    };
    $indexExists = static function (string $table, string $index) use ($database, $driver): bool {
        if ($driver === 'mysql') {
            $statement = $database->prepare(
                'SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
            );
            $statement->execute([$table, $index]);
            return (int) $statement->fetchColumn() > 0;
        }
        $statement = $database->prepare('SELECT 1 FROM sqlite_master WHERE type = "index" AND name = ?');
        $statement->execute([$index]);
        return $statement->fetchColumn() !== false;
    };
    $addIndex = static function (string $table, string $index, string $columns) use ($database, $indexExists): void {
        if (!$indexExists($table, $index)) {
            $database->exec('CREATE INDEX ' . $index . ' ON ' . $table . ' (' . $columns . ')');
        }
    };

    $addColumn('storage_drives', 'workspace_id', $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER NULL');
    $addColumn('files', 'drive_id', $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER NULL');
    $addColumn('files', 'storage_backend', $driver === 'mysql'
        ? 'VARCHAR(10) NOT NULL DEFAULT "local"'
        : 'TEXT NOT NULL DEFAULT "local"');
    $addColumn('files', 'favorite_at', $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT NULL');
    $addColumn('folders', 'drive_id', $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER NULL');
    $addColumn('folders', 'deleted_at', $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT NULL');

    if ($driver === 'mysql') {
        $database->exec(
            'UPDATE storage_drives d JOIN users u ON u.id = d.user_id
             SET d.workspace_id = u.active_workspace_id WHERE d.workspace_id IS NULL'
        );
        $database->exec(
            'UPDATE files f JOIN storage_drives d ON d.user_id = f.owner_user_id AND d.drive_number = 1
             SET f.drive_id = d.id WHERE f.drive_id IS NULL'
        );
        $database->exec(
            'UPDATE folders f JOIN storage_drives d ON d.user_id = f.owner_user_id AND d.drive_number = 1
             SET f.drive_id = d.id WHERE f.drive_id IS NULL'
        );
        $database->exec(
            'INSERT INTO storage_drives (user_id, workspace_id, username, drive_name, drive_number, created_at)
             SELECT u.id, u.active_workspace_id, u.username, CONCAT("USD-", u.username, "-001"), 1, UTC_TIMESTAMP()
             FROM users u
             WHERE NOT EXISTS (SELECT 1 FROM storage_drives d WHERE d.user_id = u.id AND d.drive_number = 1)'
        );
        $addIndex('files', 'idx_files_drive_deleted', 'drive_id, deleted_at, updated_at');
        $addIndex('folders', 'idx_folders_drive_parent', 'drive_id, parent_folder_id, deleted_at');
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_upload_reservations (
                id CHAR(32) NOT NULL,
                workspace_id BIGINT UNSIGNED NOT NULL,
                drive_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                replace_file_id BIGINT UNSIGNED NULL,
                folder_id BIGINT UNSIGNED NULL,
                object_key VARCHAR(512) NOT NULL,
                file_name VARCHAR(255) NOT NULL,
                extension VARCHAR(10) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                expected_bytes BIGINT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT "pending",
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_storage_reservation_object (object_key),
                KEY idx_storage_reservation_quota (workspace_id, status, expires_at),
                CONSTRAINT fk_storage_reservation_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_reservation_drive FOREIGN KEY (drive_id) REFERENCES storage_drives(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_reservation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_reservation_replace_file FOREIGN KEY (replace_file_id) REFERENCES files(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_reservation_folder FOREIGN KEY (folder_id) REFERENCES folders(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_favorites (
                user_id BIGINT UNSIGNED NOT NULL,
                file_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (user_id, file_id),
                CONSTRAINT fk_storage_favorite_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_favorite_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_file_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                file_id BIGINT UNSIGNED NOT NULL,
                version_number INT UNSIGNED NOT NULL,
                object_key VARCHAR(512) NOT NULL,
                size_bytes BIGINT UNSIGNED NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                created_by BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_storage_file_version (file_id, version_number),
                CONSTRAINT fk_storage_version_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_version_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_shares (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                file_id BIGINT UNSIGNED NULL,
                folder_id BIGINT UNSIGNED NULL,
                shared_with_user_id BIGINT UNSIGNED NOT NULL,
                created_by BIGINT UNSIGNED NOT NULL,
                permission VARCHAR(10) NOT NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_storage_share_user (shared_with_user_id, revoked_at, expires_at),
                KEY idx_storage_share_file (file_id, revoked_at),
                KEY idx_storage_share_folder (folder_id, revoked_at),
                CONSTRAINT fk_storage_share_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_share_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_share_folder FOREIGN KEY (folder_id) REFERENCES folders(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_share_recipient FOREIGN KEY (shared_with_user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_share_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_share_history (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                share_id BIGINT UNSIGNED NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(24) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_storage_share_history (share_id, id),
                CONSTRAINT fk_storage_share_history_share FOREIGN KEY (share_id) REFERENCES storage_shares(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_share_history_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS workspace_storage_addons (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                subscription_item_id BIGINT UNSIGNED NULL,
                additional_bytes BIGINT UNSIGNED NOT NULL,
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_storage_addons_workspace (workspace_id, active),
                CONSTRAINT fk_storage_addon_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_storage_addon_item FOREIGN KEY (subscription_item_id) REFERENCES subscription_items(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $database->exec(
            'UPDATE storage_drives SET workspace_id = (
                SELECT active_workspace_id FROM users WHERE users.id = storage_drives.user_id
             ) WHERE workspace_id IS NULL'
        );
        $database->exec(
            'UPDATE files SET drive_id = (
                SELECT id FROM storage_drives WHERE user_id = files.owner_user_id AND drive_number = 1
             ) WHERE drive_id IS NULL'
        );
        $database->exec(
            'UPDATE folders SET drive_id = (
                SELECT id FROM storage_drives WHERE user_id = folders.owner_user_id AND drive_number = 1
             ) WHERE drive_id IS NULL'
        );
        $database->exec(
            'INSERT INTO storage_drives (user_id, workspace_id, username, drive_name, drive_number, created_at)
             SELECT u.id, u.active_workspace_id, u.username, "USD-" || u.username || "-001", 1, datetime("now")
             FROM users u
             WHERE NOT EXISTS (SELECT 1 FROM storage_drives d WHERE d.user_id = u.id AND d.drive_number = 1)'
        );
        $database->exec('CREATE INDEX IF NOT EXISTS idx_files_drive_deleted ON files (drive_id, deleted_at, updated_at)');
        $database->exec('CREATE INDEX IF NOT EXISTS idx_folders_drive_parent ON folders (drive_id, parent_folder_id, deleted_at)');
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_upload_reservations (
                id TEXT PRIMARY KEY,
                workspace_id INTEGER NOT NULL,
                drive_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                replace_file_id INTEGER NULL,
                folder_id INTEGER NULL,
                object_key TEXT NOT NULL UNIQUE,
                file_name TEXT NOT NULL,
                extension TEXT NOT NULL,
                mime_type TEXT NOT NULL,
                expected_bytes INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                expires_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(drive_id) REFERENCES storage_drives(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(replace_file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY(folder_id) REFERENCES folders(id) ON DELETE SET NULL
            )'
        );
        $database->exec('CREATE INDEX IF NOT EXISTS idx_storage_reservation_quota ON storage_upload_reservations (workspace_id, status, expires_at)');
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_favorites (
                user_id INTEGER NOT NULL,
                file_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY(user_id, file_id),
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(file_id) REFERENCES files(id) ON DELETE CASCADE
            )'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_file_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_id INTEGER NOT NULL,
                version_number INTEGER NOT NULL,
                object_key TEXT NOT NULL,
                size_bytes INTEGER NOT NULL,
                mime_type TEXT NOT NULL,
                created_by INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                UNIQUE(file_id, version_number),
                FOREIGN KEY(file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE CASCADE
            )'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_shares (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                file_id INTEGER NULL,
                folder_id INTEGER NULL,
                shared_with_user_id INTEGER NOT NULL,
                created_by INTEGER NOT NULL,
                permission TEXT NOT NULL,
                expires_at TEXT NULL,
                revoked_at TEXT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY(folder_id) REFERENCES folders(id) ON DELETE CASCADE,
                FOREIGN KEY(shared_with_user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE CASCADE,
                CHECK ((file_id IS NOT NULL AND folder_id IS NULL) OR (file_id IS NULL AND folder_id IS NOT NULL)),
                CHECK (permission IN ("view", "edit", "download"))
            )'
        );
        $database->exec('CREATE INDEX IF NOT EXISTS idx_storage_share_user ON storage_shares (shared_with_user_id, revoked_at, expires_at)');
        $database->exec('CREATE INDEX IF NOT EXISTS idx_storage_share_file ON storage_shares (file_id, revoked_at)');
        $database->exec('CREATE INDEX IF NOT EXISTS idx_storage_share_folder ON storage_shares (folder_id, revoked_at)');
        $database->exec(
            'CREATE TABLE IF NOT EXISTS storage_share_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                share_id INTEGER NOT NULL,
                actor_user_id INTEGER NOT NULL,
                action TEXT NOT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(share_id) REFERENCES storage_shares(id) ON DELETE CASCADE,
                FOREIGN KEY(actor_user_id) REFERENCES users(id) ON DELETE CASCADE
            )'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS workspace_storage_addons (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                subscription_item_id INTEGER NULL,
                additional_bytes INTEGER NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(subscription_item_id) REFERENCES subscription_items(id) ON DELETE SET NULL
            )'
        );
        $database->exec('CREATE INDEX IF NOT EXISTS idx_storage_addons_workspace ON workspace_storage_addons (workspace_id, active)');
    }

    $database->exec(
        'UPDATE files SET storage_backend = "local" WHERE storage_backend IS NULL OR storage_backend = ""'
    );
};
