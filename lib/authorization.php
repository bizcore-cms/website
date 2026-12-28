<?php

declare(strict_types=1);

function bizcore_assign_role(PDO $database, int $userId, string $roleKey, ?int $workspaceId, string $assignedAt): void
{
    $roleStatement = $database->prepare('SELECT id FROM roles WHERE role_key = ?');
    $roleStatement->execute([$roleKey]);
    $roleId = $roleStatement->fetchColumn();
    if ($roleId === false) {
        throw new RuntimeException('Cannot assign an unknown BIZCORE role.');
    }

    $scopeId = $workspaceId ?? 0;
    $insert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT IGNORE INTO user_roles (user_id, role_id, workspace_id, scope_id, assigned_at) VALUES (?, ?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO user_roles (user_id, role_id, workspace_id, scope_id, assigned_at) VALUES (?, ?, ?, ?, ?)'
    );
    $insert->execute([$userId, (int) $roleId, $workspaceId, $scopeId, $assignedAt]);
}

function bizcore_user_has_permission(int $userId, string $permissionKey, ?int $workspaceId = null): bool
{
    if ($userId < 1 || trim($permissionKey) === '') {
        return false;
    }

    $database = bizcore_database();
    $statement = $database->prepare(
        'SELECT 1
         FROM user_roles user_role
         JOIN role_permissions role_permission ON role_permission.role_id = user_role.role_id
         JOIN permissions permission ON permission.id = role_permission.permission_id
         WHERE user_role.user_id = ?
           AND permission.permission_key = ?
           AND (
               user_role.workspace_id IS NULL
               OR (? IS NOT NULL AND user_role.workspace_id = ?)
           )
         LIMIT 1'
    );
    $statement->execute([$userId, $permissionKey, $workspaceId, $workspaceId]);
    return $statement->fetchColumn() !== false;
}

function bizcore_user_roles(int $userId, ?int $workspaceId = null): array
{
    if ($userId < 1) {
        return [];
    }

    $statement = bizcore_database()->prepare(
        'SELECT role.role_key, user_role.workspace_id
         FROM user_roles user_role
         JOIN roles role ON role.id = user_role.role_id
         WHERE user_role.user_id = ?
           AND (
               user_role.workspace_id IS NULL
               OR (? IS NOT NULL AND user_role.workspace_id = ?)
           )
         ORDER BY role.role_key'
    );
    $statement->execute([$userId, $workspaceId, $workspaceId]);
    return $statement->fetchAll();
}
