<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $isMysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

    $tables = $isMysql
        ? [
            'CREATE TABLE IF NOT EXISTS profiles (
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
                CONSTRAINT fk_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS roles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                role_key VARCHAR(50) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(255) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_roles_key (role_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS permissions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                permission_key VARCHAR(100) NOT NULL,
                description VARCHAR(255) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_permissions_key (permission_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS role_permissions (
                role_id BIGINT UNSIGNED NOT NULL,
                permission_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (role_id, permission_id),
                CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
                CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS user_roles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                workspace_id BIGINT UNSIGNED NULL,
                scope_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                assigned_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_user_role_scope (user_id, role_id, scope_id),
                KEY idx_user_roles_workspace (workspace_id),
                CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_user_roles_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS workspace_members (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                role VARCHAR(20) NOT NULL,
                permissions TEXT NOT NULL,
                joined_at DATETIME NULL,
                invited_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_workspace_member_v2 (workspace_id, user_id),
                KEY idx_workspace_members_user (user_id),
                CONSTRAINT fk_workspace_members_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_workspace_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS invitations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                invited_by BIGINT UNSIGNED NULL,
                email VARCHAR(255) NOT NULL,
                role ENUM("team_member") NOT NULL DEFAULT "team_member",
                token_hash CHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                accepted_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_invitations_workspace_email (workspace_id, email),
                UNIQUE KEY uq_invitations_token (token_hash),
                KEY idx_invitations_email (email),
                CONSTRAINT fk_invitations_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                CONSTRAINT fk_invitations_inviter FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS plans (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                plan_key VARCHAR(50) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description TEXT NULL,
                price_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
                currency CHAR(3) NOT NULL DEFAULT "USD",
                billing_interval VARCHAR(20) NOT NULL DEFAULT "month",
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_plans_key (plan_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS subscriptions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                plan_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(30) NOT NULL,
                provider VARCHAR(30) NULL,
                provider_subscription_id VARCHAR(191) NULL,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_subscription_provider (provider, provider_subscription_id),
                KEY idx_subscriptions_workspace (workspace_id, status),
                CONSTRAINT fk_subscriptions_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE RESTRICT,
                CONSTRAINT fk_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS addons (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                addon_key VARCHAR(50) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description TEXT NULL,
                price_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
                currency CHAR(3) NOT NULL DEFAULT "USD",
                active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_addons_key (addon_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS subscription_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                subscription_id BIGINT UNSIGNED NOT NULL,
                addon_id BIGINT UNSIGNED NULL,
                item_key VARCHAR(100) NOT NULL,
                quantity INT UNSIGNED NOT NULL DEFAULT 1,
                unit_price_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_subscription_items_subscription (subscription_id),
                CONSTRAINT fk_subscription_items_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
                CONSTRAINT fk_subscription_items_addon FOREIGN KEY (addon_id) REFERENCES addons(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                workspace_id BIGINT UNSIGNED NOT NULL,
                subscription_id BIGINT UNSIGNED NULL,
                provider VARCHAR(30) NOT NULL,
                provider_payment_id VARCHAR(191) NULL,
                amount_minor BIGINT UNSIGNED NOT NULL,
                currency CHAR(3) NOT NULL,
                status VARCHAR(30) NOT NULL,
                metadata TEXT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_payment_provider (provider, provider_payment_id),
                KEY idx_payments_workspace (workspace_id, created_at),
                CONSTRAINT fk_payments_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payments_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                notification_key VARCHAR(100) NOT NULL,
                title VARCHAR(255) NOT NULL,
                body TEXT NOT NULL,
                payload TEXT NULL,
                read_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_notifications_user (user_id, read_at, created_at),
                CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                actor_user_id BIGINT UNSIGNED NULL,
                workspace_id BIGINT UNSIGNED NULL,
                action VARCHAR(100) NOT NULL,
                entity_type VARCHAR(100) NULL,
                entity_id VARCHAR(100) NULL,
                metadata TEXT NULL,
                address_hash CHAR(64) NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_audit_logs_workspace (workspace_id, created_at),
                KEY idx_audit_logs_actor (actor_user_id, created_at),
                CONSTRAINT fk_audit_logs_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_audit_logs_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS login_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                identifier_hash CHAR(64) NOT NULL,
                address_hash CHAR(64) NOT NULL,
                successful TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_login_attempts_limiter (identifier_hash, address_hash, successful, created_at),
                KEY idx_login_attempts_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS user_preferences (
                user_id BIGINT UNSIGNED NOT NULL,
                appearance VARCHAR(10) NOT NULL DEFAULT "system",
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT fk_user_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'ALTER TABLE users MODIFY username VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
        ]
        : [
            'CREATE TABLE IF NOT EXISTS profiles (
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
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE TABLE IF NOT EXISTS roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                role_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS permissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                permission_key TEXT NOT NULL UNIQUE,
                description TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS role_permissions (
                role_id INTEGER NOT NULL,
                permission_id INTEGER NOT NULL,
                PRIMARY KEY (role_id, permission_id),
                FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE,
                FOREIGN KEY(permission_id) REFERENCES permissions(id) ON DELETE CASCADE
            )',
            'CREATE TABLE IF NOT EXISTS user_roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                role_id INTEGER NOT NULL,
                workspace_id INTEGER NULL,
                scope_id INTEGER NOT NULL DEFAULT 0,
                assigned_at TEXT NOT NULL,
                UNIQUE(user_id, role_id, scope_id),
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE RESTRICT,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_user_roles_workspace ON user_roles(workspace_id)',
            'CREATE TABLE IF NOT EXISTS workspace_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role TEXT NOT NULL CHECK(role IN ("host","team_member")),
                permissions TEXT NOT NULL DEFAULT "{}",
                joined_at TEXT NULL,
                invited_at TEXT NOT NULL,
                UNIQUE(workspace_id, user_id),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_workspace_members_user ON workspace_members(user_id)',
            'CREATE TABLE IF NOT EXISTS invitations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                invited_by INTEGER NULL,
                email TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT "team_member" CHECK(role = "team_member"),
                token_hash TEXT NOT NULL UNIQUE,
                expires_at TEXT NOT NULL,
                accepted_at TEXT NULL,
                created_at TEXT NOT NULL,
                UNIQUE(workspace_id, email),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
                FOREIGN KEY(invited_by) REFERENCES users(id) ON DELETE SET NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_invitations_email ON invitations(email)',
            'CREATE TABLE IF NOT EXISTS plans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                plan_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT NULL,
                price_minor INTEGER NOT NULL DEFAULT 0,
                currency TEXT NOT NULL DEFAULT "USD",
                billing_interval TEXT NOT NULL DEFAULT "month",
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                plan_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                provider TEXT NULL,
                provider_subscription_id TEXT NULL,
                starts_at TEXT NULL,
                ends_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(provider, provider_subscription_id),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE RESTRICT,
                FOREIGN KEY(plan_id) REFERENCES plans(id) ON DELETE RESTRICT
            )',
            'CREATE INDEX IF NOT EXISTS idx_subscriptions_workspace ON subscriptions(workspace_id, status)',
            'CREATE TABLE IF NOT EXISTS addons (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                addon_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT NULL,
                price_minor INTEGER NOT NULL DEFAULT 0,
                currency TEXT NOT NULL DEFAULT "USD",
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS subscription_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                subscription_id INTEGER NOT NULL,
                addon_id INTEGER NULL,
                item_key TEXT NOT NULL,
                quantity INTEGER NOT NULL DEFAULT 1,
                unit_price_minor INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                FOREIGN KEY(subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
                FOREIGN KEY(addon_id) REFERENCES addons(id) ON DELETE RESTRICT
            )',
            'CREATE INDEX IF NOT EXISTS idx_subscription_items_subscription ON subscription_items(subscription_id)',
            'CREATE TABLE IF NOT EXISTS payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workspace_id INTEGER NOT NULL,
                subscription_id INTEGER NULL,
                provider TEXT NOT NULL,
                provider_payment_id TEXT NULL,
                amount_minor INTEGER NOT NULL,
                currency TEXT NOT NULL,
                status TEXT NOT NULL,
                metadata TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(provider, provider_payment_id),
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE RESTRICT,
                FOREIGN KEY(subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_payments_workspace ON payments(workspace_id, created_at)',
            'CREATE TABLE IF NOT EXISTS notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                notification_key TEXT NOT NULL,
                title TEXT NOT NULL,
                body TEXT NOT NULL,
                payload TEXT NULL,
                read_at TEXT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications(user_id, read_at, created_at)',
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_user_id INTEGER NULL,
                workspace_id INTEGER NULL,
                action TEXT NOT NULL,
                entity_type TEXT NULL,
                entity_id TEXT NULL,
                metadata TEXT NULL,
                address_hash TEXT NULL,
                created_at TEXT NOT NULL,
                FOREIGN KEY(actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY(workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_audit_logs_workspace ON audit_logs(workspace_id, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_audit_logs_actor ON audit_logs(actor_user_id, created_at)',
            'CREATE TABLE IF NOT EXISTS login_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                identifier_hash TEXT NOT NULL,
                address_hash TEXT NOT NULL,
                successful INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_login_attempts_limiter ON login_attempts(identifier_hash, address_hash, successful, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_login_attempts_created ON login_attempts(created_at)',
            'CREATE TABLE IF NOT EXISTS user_preferences (
                user_id INTEGER PRIMARY KEY,
                appearance TEXT NOT NULL DEFAULT "system" CHECK(appearance IN ("light","dark","system")),
                updated_at TEXT NOT NULL,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )',
        ];

    foreach ($tables as $statement) {
        $database->exec($statement);
    }

    if ($isMysql) {
        $copyProfiles = 'INSERT INTO profiles
            (user_id, company_name, company_address, company_phone, company_email, company_website,
             social_media, personal_email, mobile_phone, profile_image_filename, completed_at, created_at, updated_at)
            SELECT old.user_id, old.company_name, old.company_address, old.company_phone, old.company_email,
                   old.company_website, old.social_media, old.personal_email, old.mobile_phone,
                   old.profile_image_filename, old.completed_at, old.created_at, old.updated_at
            FROM onboarding_profiles old
            LEFT JOIN profiles current ON current.user_id = old.user_id
            WHERE current.user_id IS NULL';
        $copyMembers = 'INSERT INTO workspace_members
            (id, workspace_id, user_id, role, permissions, joined_at, invited_at)
            SELECT old.id, old.workspace_id, old.user_id, old.role, old.permissions, old.joined_at, old.invited_at
            FROM workspace_memberships old
            LEFT JOIN workspace_members current ON current.workspace_id = old.workspace_id AND current.user_id = old.user_id
            WHERE current.id IS NULL';
        $copyInvitations = 'INSERT INTO invitations
            (id, workspace_id, email, role, token_hash, expires_at, accepted_at, created_at)
            SELECT old.id, old.workspace_id, old.email, "team_member", old.token_hash, old.expires_at, old.accepted_at, old.created_at
            FROM workspace_invites old
            LEFT JOIN invitations current ON current.workspace_id = old.workspace_id AND current.email = old.email
            WHERE current.id IS NULL';
    } else {
        $copyProfiles = 'INSERT INTO profiles
            (user_id, company_name, company_address, company_phone, company_email, company_website,
             social_media, personal_email, mobile_phone, profile_image_filename, completed_at, created_at, updated_at)
            SELECT old.user_id, old.company_name, old.company_address, old.company_phone, old.company_email,
                   old.company_website, old.social_media, old.personal_email, old.mobile_phone,
                   old.profile_image_filename, old.completed_at, old.created_at, old.updated_at
            FROM onboarding_profiles old
            WHERE NOT EXISTS (SELECT 1 FROM profiles current WHERE current.user_id = old.user_id)';
        $copyMembers = 'INSERT INTO workspace_members
            (id, workspace_id, user_id, role, permissions, joined_at, invited_at)
            SELECT old.id, old.workspace_id, old.user_id, old.role, old.permissions, old.joined_at, old.invited_at
            FROM workspace_memberships old
            WHERE NOT EXISTS (
                SELECT 1 FROM workspace_members current
                WHERE current.workspace_id = old.workspace_id AND current.user_id = old.user_id
            )';
        $copyInvitations = 'INSERT INTO invitations
            (id, workspace_id, email, role, token_hash, expires_at, accepted_at, created_at)
            SELECT old.id, old.workspace_id, old.email, "team_member", old.token_hash, old.expires_at, old.accepted_at, old.created_at
            FROM workspace_invites old
            WHERE NOT EXISTS (
                SELECT 1 FROM invitations current
                WHERE current.workspace_id = old.workspace_id AND current.email = old.email
            )';
    }

    $database->exec($copyProfiles);
    $database->exec($copyMembers);
    $database->exec($copyInvitations);

    $roles = [
        ['free_member', 'Free Member', 'Individual account with free membership access.'],
        ['host', 'Host', 'Workspace owner with workspace and billing permissions.'],
        ['team_member', 'Team Member', 'Member of another account’s workspace with limited permissions.'],
        ['admin', 'Administrator', 'Privileged platform administration role.'],
    ];
    $roleStatement = $database->prepare(
        $isMysql
            ? 'INSERT INTO roles (role_key, name, description) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)'
            : 'INSERT INTO roles (role_key, name, description) VALUES (?, ?, ?) ON CONFLICT(role_key) DO UPDATE SET name = excluded.name, description = excluded.description'
    );
    foreach ($roles as $role) {
        $roleStatement->execute($role);
    }

    $permissions = [
        ['dashboard.view', 'View the workspace dashboard.'],
        ['workspace.manage', 'Manage the workspace profile and settings.'],
        ['team.invite', 'Invite members to the workspace.'],
        ['team.manage', 'Manage workspace members and permissions.'],
        ['billing.manage', 'Manage workspace plans and billing.'],
        ['storage.manage', 'Manage workspace storage.'],
        ['apps.request', 'Request access to paid applications.'],
        ['apps.manage', 'Manage workspace application access.'],
        ['account.manage', 'Manage personal account settings.'],
        ['admin.access', 'Access the protected administration portal.'],
    ];
    $permissionStatement = $database->prepare(
        $isMysql
            ? 'INSERT INTO permissions (permission_key, description) VALUES (?, ?) ON DUPLICATE KEY UPDATE description = VALUES(description)'
            : 'INSERT INTO permissions (permission_key, description) VALUES (?, ?) ON CONFLICT(permission_key) DO UPDATE SET description = excluded.description'
    );
    foreach ($permissions as $permission) {
        $permissionStatement->execute($permission);
    }

    $rolePermissions = [
        'free_member' => ['dashboard.view', 'apps.request', 'account.manage'],
        'host' => ['dashboard.view', 'workspace.manage', 'team.invite', 'team.manage', 'billing.manage', 'storage.manage', 'apps.manage', 'account.manage'],
        'team_member' => ['dashboard.view', 'apps.request', 'account.manage'],
        'admin' => ['dashboard.view', 'admin.access'],
    ];
    $roleIdStatement = $database->prepare('SELECT id FROM roles WHERE role_key = ?');
    $permissionIdStatement = $database->prepare('SELECT id FROM permissions WHERE permission_key = ?');
    $rolePermissionStatement = $database->prepare(
        $isMysql
            ? 'INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)'
            : 'INSERT OR IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)'
    );
    foreach ($rolePermissions as $roleKey => $permissionKeys) {
        $roleIdStatement->execute([$roleKey]);
        $roleId = (int) $roleIdStatement->fetchColumn();
        foreach ($permissionKeys as $permissionKey) {
            $permissionIdStatement->execute([$permissionKey]);
            $rolePermissionStatement->execute([$roleId, (int) $permissionIdStatement->fetchColumn()]);
        }
    }

    $now = gmdate('Y-m-d H:i:s');
    $plans = [
        ['free', 'Free', 'Individual free membership.', 0],
        ['free_trial', 'Free Trial', '30-day workspace trial.', 0],
    ];
    $planStatement = $database->prepare(
        $isMysql
            ? 'INSERT INTO plans (plan_key, name, description, price_minor, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)'
            : 'INSERT INTO plans (plan_key, name, description, price_minor, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(plan_key) DO UPDATE SET name = excluded.name, description = excluded.description'
    );
    foreach ($plans as [$key, $name, $description, $price]) {
        $planStatement->execute([$key, $name, $description, $price, $now, $now]);
    }

    $insertUserRole = $database->prepare(
        'INSERT ' . ($isMysql ? 'IGNORE ' : 'OR IGNORE ')
        . 'INTO user_roles (user_id, role_id, workspace_id, scope_id, assigned_at)
           SELECT u.id, r.id, ?, ?, ?
           FROM users u
           JOIN roles r ON r.role_key = ?
           WHERE u.id = ?'
    );
    $usersStatement = $database->query('SELECT id, primary_role, active_workspace_id, created_at FROM users');
    foreach ($usersStatement->fetchAll() as $user) {
        $workspaceId = (int) ($user['active_workspace_id'] ?? 0);
        $roleKey = (string) $user['primary_role'] === 'host' && $workspaceId > 0
            ? 'host'
            : 'free_member';
        $insertUserRole->execute([
            $workspaceId > 0 && $roleKey === 'host' ? $workspaceId : null,
            $workspaceId > 0 && $roleKey === 'host' ? $workspaceId : 0,
            $user['created_at'],
            $roleKey,
            $user['id'],
        ]);
    }

    $membershipRoles = $database->query('SELECT workspace_id, user_id, role, invited_at FROM workspace_members');
    foreach ($membershipRoles->fetchAll() as $membership) {
        if (!in_array($membership['role'], ['host', 'team_member'], true)) {
            continue;
        }
        $insertUserRole->execute([
            $membership['workspace_id'],
            $membership['workspace_id'],
            $membership['invited_at'],
            $membership['role'],
            $membership['user_id'],
        ]);
    }
};
