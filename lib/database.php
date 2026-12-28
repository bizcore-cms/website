<?php

declare(strict_types=1);

function bizcore_database(): PDO
{
    static $database = null;
    if ($database instanceof PDO) {
        return $database;
    }

    $dsn = getenv('BIZCORE_DB_DSN') ?: null;
    if (!$dsn && getenv('BIZCORE_DB_HOST') && getenv('BIZCORE_DB_NAME')) {
        $port = getenv('BIZCORE_DB_PORT') ?: '3306';
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            getenv('BIZCORE_DB_HOST'),
            $port,
            getenv('BIZCORE_DB_NAME')
        );
    }

    if ($dsn) {
        $database = new PDO($dsn, getenv('BIZCORE_DB_USER') ?: null, getenv('BIZCORE_DB_PASSWORD') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } else {
        $directory = dirname(__DIR__) . '/data';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $database = new PDO('sqlite:' . $directory . '/bizcore.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $database->exec('PRAGMA foreign_keys = ON');
    }
    bizcore_initialize_database($database);
    require_once __DIR__ . '/migrations.php';
    bizcore_run_migrations($database);
    return $database;
}

function bizcore_initialize_database(PDO $database): void
{
    if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $statements = [
            'CREATE TABLE IF NOT EXISTS users (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                first_name VARCHAR(100) NOT NULL,
                last_name VARCHAR(100) NOT NULL,
                email VARCHAR(255) NOT NULL,
                username VARCHAR(10) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                email_verified_at DATETIME NULL,
                terms_accepted_at DATETIME NOT NULL,
                primary_role VARCHAR(30) NOT NULL DEFAULT "free",
                active_workspace_id BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_users_email (email),
                UNIQUE KEY uq_users_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspaces (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(255) NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                plan VARCHAR(50) NOT NULL DEFAULT "free_trial",
                trial_ends_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_workspaces_owner (owner_user_id),
                CONSTRAINT fk_workspaces_owner FOREIGN KEY (owner_user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_memberships (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                role VARCHAR(20) NOT NULL,
                permissions JSON NOT NULL,
                joined_at DATETIME NULL,
                invited_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_workspace_member (workspace_id, user_id),
                KEY idx_memberships_user (user_id),
                CONSTRAINT fk_membership_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id),
                CONSTRAINT fk_membership_user FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_invites (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                email VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT "team_member",
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                accepted_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_workspace_invite (workspace_id, email),
                CONSTRAINT fk_invite_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS email_verification_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_email_verification_token (token_hash),
                KEY idx_email_verification_user (user_id),
                CONSTRAINT fk_email_verification_user FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_password_reset_token (token_hash),
                KEY idx_password_reset_user (user_id),
                CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS storage_drives (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                username VARCHAR(10) NOT NULL,
                drive_name VARCHAR(30) NOT NULL,
                drive_number INT UNSIGNED NOT NULL,
                deleted_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_drive_name (drive_name),
                UNIQUE KEY uq_user_drive_number (user_id, drive_number),
                KEY idx_storage_drives_user (user_id),
                CONSTRAINT fk_storage_drive_user FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS onboarding_profiles (
                user_id BIGINT UNSIGNED NOT NULL,
                company_name VARCHAR(255) NOT NULL,
                company_address TEXT NULL,
                company_phone VARCHAR(50) NULL,
                company_email VARCHAR(255) NOT NULL,
                company_website VARCHAR(255) NULL,
                social_media TEXT NULL,
                personal_email VARCHAR(255) NOT NULL,
                mobile_phone VARCHAR(50) NULL,
                profile_image_filename VARCHAR(50) NULL,
                completed_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT fk_onboarding_profile_user FOREIGN KEY (user_id) REFERENCES users(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
        foreach ($statements as $statement) {
            $database->exec($statement);
        }
        return;
    }

    $database->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            email_verified_at TEXT NULL,
            terms_accepted_at TEXT NOT NULL,
            primary_role TEXT NOT NULL DEFAULT "free",
            active_workspace_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS workspaces (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            owner_user_id INTEGER NOT NULL,
            plan TEXT NOT NULL DEFAULT "free_trial",
            trial_ends_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY(owner_user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS workspace_memberships (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            workspace_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL CHECK(role IN ("host","team_member")),
            permissions TEXT NOT NULL DEFAULT "{}",
            joined_at TEXT NULL,
            invited_at TEXT NOT NULL,
            UNIQUE(workspace_id, user_id),
            FOREIGN KEY(workspace_id) REFERENCES workspaces(id),
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS workspace_invites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            workspace_id INTEGER NOT NULL,
            email TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "team_member",
            token_hash TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            accepted_at TEXT NULL,
            created_at TEXT NOT NULL,
            UNIQUE(workspace_id, email),
            FOREIGN KEY(workspace_id) REFERENCES workspaces(id)
        );
        CREATE TABLE IF NOT EXISTS email_verification_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            expires_at TEXT NOT NULL,
            used_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            expires_at TEXT NOT NULL,
            used_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS storage_drives (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            username TEXT NOT NULL,
            drive_name TEXT NOT NULL UNIQUE,
            drive_number INTEGER NOT NULL,
            deleted_at TEXT NULL,
            created_at TEXT NOT NULL,
            UNIQUE(user_id, drive_number),
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE TABLE IF NOT EXISTS onboarding_profiles (
            user_id INTEGER PRIMARY KEY,
            company_name TEXT NOT NULL,
            company_address TEXT NULL,
            company_phone TEXT NULL,
            company_email TEXT NOT NULL,
            company_website TEXT NULL,
            social_media TEXT NULL,
            personal_email TEXT NOT NULL,
            mobile_phone TEXT NULL,
            profile_image_filename TEXT NULL,
            completed_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id)
        );
        CREATE INDEX IF NOT EXISTS idx_users_email ON users(email);
        CREATE INDEX IF NOT EXISTS idx_users_username ON users(username);
        CREATE INDEX IF NOT EXISTS idx_memberships_user ON workspace_memberships(user_id);
        CREATE INDEX IF NOT EXISTS idx_drives_user ON storage_drives(user_id);'
    );
}
