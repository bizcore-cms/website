<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/billing.php';

function bizcore_invite_workspace_member(int $inviterId, string $email): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        throw new InvalidArgumentException('Enter a valid invitation email address.');
    }
    $database = bizcore_database();
    $workspaceId = bizcore_billing_workspace($inviterId);
    if (!bizcore_user_has_permission($inviterId, 'team.invite', $workspaceId)) {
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
    $database->beginTransaction();
    try {
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $database->prepare('SELECT id FROM workspaces WHERE id = ? FOR UPDATE')->execute([$workspaceId]);
        }
        $pending = $database->prepare(
            'SELECT COUNT(*) FROM invitations
             WHERE workspace_id = ? AND accepted_at IS NULL AND expires_at > ?'
        );
        $pending->execute([$workspaceId, $now]);
        $existingPending = $database->prepare(
            'SELECT 1 FROM invitations
             WHERE workspace_id = ? AND LOWER(email) = LOWER(?) AND accepted_at IS NULL AND expires_at > ?'
        );
        $existingPending->execute([$workspaceId, $email, $now]);
        if ($existingPending->fetchColumn() === false) {
            $activeMembers = $database->prepare(
                'SELECT COUNT(*) FROM workspace_members
                 WHERE workspace_id = ? AND role = "team_member" AND joined_at IS NOT NULL'
            );
            $activeMembers->execute([$workspaceId]);
            $billing = bizcore_billing_snapshot($workspaceId);
            if ($billing['trial_expired']) {
                throw new RuntimeException('Your trial has ended. Upgrade before inviting team members.');
            }
            if ((int) $activeMembers->fetchColumn() + (int) $pending->fetchColumn() >= $billing['team_member_seat_limit']) {
                throw new RuntimeException('No team seats are available. Upgrade your plan or add seats before inviting someone.');
            }
        }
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
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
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
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $database->prepare('SELECT id FROM workspaces WHERE id = ? FOR UPDATE')->execute([$workspaceId]);
        }
        $activeMembers = $database->prepare(
            'SELECT COUNT(*) FROM workspace_members
             WHERE workspace_id = ? AND role = "team_member" AND joined_at IS NOT NULL'
        );
        $activeMembers->execute([$workspaceId]);
        $billing = bizcore_billing_snapshot($workspaceId);
        if ($billing['trial_expired']) {
            throw new RuntimeException('The workspace trial has ended. Ask the Host to upgrade before accepting the invitation.');
        }
        if ((int) $activeMembers->fetchColumn() >= $billing['team_member_seat_limit']) {
            throw new RuntimeException('The workspace has no team seats available. Ask the Host to add seats before accepting.');
        }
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

function bizcore_workspace_feature_allowed(int $userId, int $workspaceId, string $feature): bool
{
    if (!in_array($feature, ['storage', 'calendar', 'apps', 'documents', 'collaboration'], true)) {
        return false;
    }
    if (bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        return true;
    }
    $statement = bizcore_database()->prepare(
        'SELECT permissions FROM workspace_members
         WHERE workspace_id = ? AND user_id = ? AND role = "team_member" AND joined_at IS NOT NULL'
    );
    $statement->execute([$workspaceId, $userId]);
    $rawPermissions = $statement->fetchColumn();
    if ($rawPermissions === false) {
        return false;
    }
    $permissions = json_decode((string) $rawPermissions, true);
    return !is_array($permissions) || !array_key_exists($feature, $permissions)
        ? true
        : (bool) $permissions[$feature];
}

function bizcore_workspace_update_member_permissions(int $hostId, int $memberId, array $input): void
{
    $workspaceId = bizcore_billing_workspace($hostId);
    if (!bizcore_user_has_permission($hostId, 'team.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can change Team Member permissions.');
    }
    $member = bizcore_database()->prepare(
        'SELECT id FROM workspace_members
         WHERE workspace_id = ? AND user_id = ? AND role = "team_member" AND joined_at IS NOT NULL'
    );
    $member->execute([$workspaceId, $memberId]);
    if ($member->fetchColumn() === false) {
        throw new RuntimeException('That Team Member is not active in this workspace.');
    }
    $permissions = [];
    foreach (['storage', 'calendar', 'apps', 'documents', 'collaboration'] as $feature) {
        $permissions[$feature] = !empty($input[$feature]);
    }
    $serialized = json_encode($permissions, JSON_THROW_ON_ERROR);
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        $database->prepare(
            'UPDATE workspace_members SET permissions = ? WHERE workspace_id = ? AND user_id = ?'
        )->execute([$serialized, $workspaceId, $memberId]);
        $database->prepare(
            'UPDATE workspace_memberships SET permissions = ? WHERE workspace_id = ? AND user_id = ?'
        )->execute([$serialized, $workspaceId, $memberId]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function bizcore_workspace_team_data(int $hostId): array
{
    $workspaceId = bizcore_billing_workspace($hostId);
    if (!bizcore_user_has_permission($hostId, 'team.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can manage workspace members.');
    }
    $database = bizcore_database();
    $members = $database->prepare(
        'SELECT u.id, u.first_name, u.last_name, u.email, wm.permissions, wm.joined_at
         FROM workspace_members wm JOIN users u ON u.id = wm.user_id
         WHERE wm.workspace_id = ? AND wm.role = "team_member" AND wm.joined_at IS NOT NULL
         ORDER BY u.first_name, u.last_name, u.id'
    );
    $members->execute([$workspaceId]);
    $invitations = $database->prepare(
        'SELECT id, email, expires_at, created_at FROM invitations
         WHERE workspace_id = ? AND accepted_at IS NULL AND expires_at > ?
         ORDER BY created_at, id'
    );
    $invitations->execute([$workspaceId, gmdate('Y-m-d H:i:s')]);
    $billing = bizcore_billing_snapshot($workspaceId);
    $seatStatement = $database->prepare(
        'SELECT COUNT(*) FROM workspace_members
         WHERE workspace_id = ? AND role IN ("host", "team_member") AND joined_at IS NOT NULL'
    );
    $seatStatement->execute([$workspaceId]);
    $memberRows = $members->fetchAll();
    $invitationRows = $invitations->fetchAll();
    $occupiedSeats = (int) $seatStatement->fetchColumn() + count($invitationRows);
    return [
        'members' => $memberRows,
        'invitations' => $invitationRows,
        'occupied_seats' => $occupiedSeats,
        'seat_limit' => $billing['seat_total_limit'],
        'team_member_seat_limit' => $billing['team_member_seat_limit'],
        'team_member_seats_remaining' => max(0, $billing['team_member_seat_limit'] - count($memberRows) - count($invitationRows)),
    ];
}

function bizcore_workspace_remove_member(int $hostId, int $memberId): void
{
    $workspaceId = bizcore_billing_workspace($hostId);
    if (!bizcore_user_has_permission($hostId, 'team.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can remove workspace members.');
    }
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        $member = $database->prepare(
            'SELECT wm.user_id, u.active_workspace_id FROM workspace_members wm JOIN users u ON u.id = wm.user_id
             WHERE wm.workspace_id = ? AND wm.user_id = ? AND wm.role = "team_member" AND wm.joined_at IS NOT NULL'
        );
        $member->execute([$workspaceId, $memberId]);
        $row = $member->fetch();
        if (!$row) {
            throw new RuntimeException('That Team Member is not active in this workspace.');
        }
        $otherWorkspace = $database->prepare(
            'SELECT workspace_id FROM workspace_members
             WHERE user_id = ? AND workspace_id <> ? AND joined_at IS NOT NULL
             ORDER BY CASE WHEN role = "host" THEN 0 ELSE 1 END, workspace_id LIMIT 1'
        );
        $otherWorkspace->execute([$memberId, $workspaceId]);
        $replacementWorkspaceId = (int) $otherWorkspace->fetchColumn();
        $database->prepare('DELETE FROM calendar_permissions WHERE user_id = ? AND calendar_id IN (SELECT id FROM calendars WHERE workspace_id = ?)')
            ->execute([$memberId, $workspaceId]);
        $database->prepare('DELETE FROM user_roles WHERE user_id = ? AND workspace_id = ?')->execute([$memberId, $workspaceId]);
        $database->prepare('DELETE FROM workspace_memberships WHERE workspace_id = ? AND user_id = ?')->execute([$workspaceId, $memberId]);
        $database->prepare('DELETE FROM workspace_members WHERE workspace_id = ? AND user_id = ?')->execute([$workspaceId, $memberId]);
        if ((int) $row['active_workspace_id'] === $workspaceId) {
            $database->prepare('UPDATE users SET active_workspace_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$replacementWorkspaceId > 0 ? $replacementWorkspaceId : null, gmdate('Y-m-d H:i:s'), $memberId]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    bizcore_create_notification(
        $memberId,
        'workspace',
        'Workspace access removed',
        'Your membership in this workspace has ended.',
        'index.php?view=dashboard'
    );
}
