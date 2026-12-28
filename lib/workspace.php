<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/notifications.php';

function bizcore_invite_workspace_member(int $inviterId, string $email): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        throw new InvalidArgumentException('Enter a valid invitation email address.');
    }
    $database = bizcore_database();
    $userStatement = $database->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $userStatement->execute([$inviterId]);
    $workspaceId = (int) $userStatement->fetchColumn();
    if ($workspaceId < 1 || !bizcore_user_has_permission($inviterId, 'team.invite', $workspaceId)) {
        throw new RuntimeException('You do not have permission to invite workspace members.');
    }
    $existingUser = $database->prepare('SELECT id FROM users WHERE LOWER(email) = ?');
    $existingUser->execute([$email]);
    $inviteeId = $existingUser->fetchColumn();
    if ($inviteeId !== false) {
        $membership = $database->prepare(
            'SELECT 1 FROM workspace_members WHERE workspace_id = ? AND user_id = ? AND joined_at IS NOT NULL'
        );
        $membership->execute([$workspaceId, (int) $inviteeId]);
        if ($membership->fetchColumn()) {
            throw new RuntimeException('That user is already an active workspace member.');
        }
    }
    $token = bin2hex(random_bytes(32));
    $now = gmdate('Y-m-d H:i:s');
    $expires = gmdate('Y-m-d H:i:s', time() + 7 * 86400);
    $insert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO invitations (workspace_id, invited_by, email, role, token_hash, expires_at, created_at)
               VALUES (?, ?, ?, "team_member", ?, ?, ?)
               ON DUPLICATE KEY UPDATE invited_by = VALUES(invited_by), token_hash = VALUES(token_hash),
                   expires_at = VALUES(expires_at), accepted_at = NULL, created_at = VALUES(created_at)'
            : 'INSERT INTO invitations (workspace_id, invited_by, email, role, token_hash, expires_at, created_at)
               VALUES (?, ?, ?, "team_member", ?, ?, ?)
               ON CONFLICT(workspace_id, email) DO UPDATE SET invited_by = excluded.invited_by,
                   token_hash = excluded.token_hash, expires_at = excluded.expires_at, accepted_at = NULL,
                   created_at = excluded.created_at'
    );
    $insert->execute([$workspaceId, $inviterId, $email, hash('sha256', $token), $expires, $now]);
    $workspace = $database->prepare('SELECT name FROM workspaces WHERE id = ?');
    $workspace->execute([$workspaceId]);
    $workspaceName = (string) $workspace->fetchColumn();
    $inviter = $database->prepare('SELECT first_name FROM users WHERE id = ?');
    $inviter->execute([$inviterId]);
    $inviterName = (string) $inviter->fetchColumn();
    $invitationUrl = bizcore_app_url('account.php?action=accept-invitation&token=' . urlencode($token));
    if ($inviteeId !== false) {
        bizcore_create_notification(
            (int) $inviteeId,
            'workspace',
            'New team invitation',
            'You have been invited to join ' . $workspaceName . '.',
            $invitationUrl
        );
    }
    $sent = bizcore_send_email_template('team_invitation', $email, [
        'inviter' => $inviterName,
        'workspace' => $workspaceName,
        'url' => $invitationUrl,
    ]);
    return ['email_sent' => $sent, 'url' => $invitationUrl, 'workspace_id' => $workspaceId];
}

function bizcore_workspace_invitation_preview(int $userId, string $token): ?array
{
    if ($userId < 1 || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $statement = bizcore_database()->prepare(
        'SELECT i.id, i.workspace_id, i.invited_by, i.email, i.expires_at, w.name AS workspace_name, u.first_name AS inviter_name
         FROM invitations i JOIN workspaces w ON w.id = i.workspace_id
         LEFT JOIN users u ON u.id = i.invited_by
         WHERE i.token_hash = ? AND i.accepted_at IS NULL AND i.expires_at >= ? AND LOWER(i.email) = (
             SELECT LOWER(email) FROM users WHERE id = ?
         )'
    );
    $statement->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s'), $userId]);
    return $statement->fetch() ?: null;
}

function bizcore_accept_workspace_invitation(int $userId, string $token): int
{
    $database = bizcore_database();
    $invitation = bizcore_workspace_invitation_preview($userId, $token);
    if (!$invitation) {
        throw new RuntimeException('This invitation is invalid, expired, already used, or belongs to another email address.');
    }
    $workspaceId = (int) $invitation['workspace_id'];
    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        $database->prepare(
            'INSERT INTO workspace_members (workspace_id, user_id, role, permissions, joined_at, invited_at)
             VALUES (?, ?, "team_member", "{}", ?, ?)'
        )->execute([$workspaceId, $userId, $now, $now]);
        $database->prepare(
            'INSERT INTO workspace_memberships (workspace_id, user_id, role, permissions, joined_at, invited_at)
             VALUES (?, ?, "team_member", "{}", ?, ?)'
        )->execute([$workspaceId, $userId, $now, $now]);
        bizcore_assign_role($database, $userId, 'team_member', $workspaceId, $now);
        $mysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $database->prepare(
            'INSERT ' . ($mysql ? 'IGNORE ' : '') . 'INTO application_installations (workspace_id, application_id, installed_by, installed_at)
             SELECT ?, id, (SELECT owner_user_id FROM workspaces WHERE id = ?), ?
             FROM applications WHERE mandatory = 1'
             . ($mysql ? '' : ' ON CONFLICT(workspace_id, application_id) DO NOTHING')
        )->execute([$workspaceId, $workspaceId, $now]);
        $calendarPermissions = $database->prepare(
            'INSERT ' . ($mysql ? 'IGNORE ' : '') . 'INTO calendar_permissions (calendar_id, user_id, permission, updated_at)
             SELECT id, ?, member_permission, ? FROM calendars
             WHERE workspace_id = ? AND calendar_type = "shared"'
             . ($mysql ? '' : ' ON CONFLICT(calendar_id, user_id) DO NOTHING')
        );
        $calendarPermissions->execute([$userId, $now, $workspaceId]);
        $database->prepare('UPDATE invitations SET accepted_at = ? WHERE id = ? AND accepted_at IS NULL')
            ->execute([$now, (int) $invitation['id']]);
        $database->prepare('UPDATE users SET active_workspace_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$workspaceId, $now, $userId]);
        $notifyUserId = (int) ($invitation['invited_by'] ?? 0);
        if ($notifyUserId < 1) {
            $owner = $database->prepare('SELECT owner_user_id FROM workspaces WHERE id = ?');
            $owner->execute([$workspaceId]);
            $notifyUserId = (int) $owner->fetchColumn();
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    bizcore_create_notification(
        $notifyUserId,
        'workspace',
        'Team invitation accepted',
        (string) $invitation['email'] . ' joined ' . (string) $invitation['workspace_name'] . '.',
        'index.php?view=dashboard'
    );
    return $workspaceId;
}

function bizcore_user_workspaces(int $userId): array
{
    $statement = bizcore_database()->prepare(
        'SELECT w.id, w.name, wm.role FROM workspace_members wm
         JOIN workspaces w ON w.id = wm.workspace_id
         WHERE wm.user_id = ? AND wm.joined_at IS NOT NULL ORDER BY w.name, w.id'
    );
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function bizcore_switch_workspace(int $userId, int $workspaceId): void
{
    $membership = bizcore_database()->prepare(
        'SELECT 1 FROM workspace_members WHERE user_id = ? AND workspace_id = ? AND joined_at IS NOT NULL'
    );
    $membership->execute([$userId, $workspaceId]);
    if (!$membership->fetchColumn()) {
        throw new RuntimeException('You are not an active member of that workspace.');
    }
    bizcore_database()->prepare('UPDATE users SET active_workspace_id = ?, updated_at = ? WHERE id = ?')
        ->execute([$workspaceId, gmdate('Y-m-d H:i:s'), $userId]);
}
