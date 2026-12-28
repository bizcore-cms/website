<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const BIZCORE_ONBOARDING_STEP_COUNT = 10;

function bizcore_onboarding_profile(int $userId): ?array
{
    if ($userId < 1) {
        return null;
    }

    $statement = bizcore_database()->prepare('SELECT * FROM profiles WHERE user_id = ?');
    $statement->execute([$userId]);
    $profile = $statement->fetch();
    return $profile ?: null;
}

function bizcore_onboarding_is_complete(array $user): bool
{
    if ((int) ($user['id'] ?? 0) < 1) {
        return true;
    }

    $profile = bizcore_onboarding_profile((int) $user['id']);
    return $profile !== null && !empty($profile['completed_at']);
}

function bizcore_onboarding_draft(array $user): array
{
    $userId = (int) $user['id'];
    $savedDraft = $_SESSION['onboarding_draft'] ?? null;
    if (
        is_array($savedDraft)
        && (int) ($savedDraft['user_id'] ?? 0) === $userId
        && is_array($savedDraft['values'] ?? null)
    ) {
        return $savedDraft['values'];
    }

    $profile = bizcore_onboarding_profile($userId);
    $companyName = (string) ($profile['company_name'] ?? '');
    if ($companyName === '' && !empty($user['active_workspace_id'])) {
        $workspaceStatement = bizcore_database()->prepare(
            'SELECT name FROM workspaces WHERE id = ? AND owner_user_id = ?'
        );
        $workspaceStatement->execute([(int) $user['active_workspace_id'], $userId]);
        $companyName = (string) ($workspaceStatement->fetchColumn() ?: '');
    }

    return [
        'company_name' => $companyName,
        'company_address' => (string) ($profile['company_address'] ?? ''),
        'company_phone' => (string) ($profile['company_phone'] ?? ''),
        'company_email' => (string) ($profile['company_email'] ?? $user['email']),
        'company_website' => (string) ($profile['company_website'] ?? ''),
        'social_media' => (string) ($profile['social_media'] ?? ''),
        'first_name' => (string) $user['first_name'],
        'last_name' => (string) $user['last_name'],
        'personal_email' => (string) ($profile['personal_email'] ?? $user['email']),
        'mobile_phone' => (string) ($profile['mobile_phone'] ?? ''),
        'profile_image_filename' => (string) ($profile['profile_image_filename'] ?? ''),
    ];
}

function bizcore_onboarding_highest_step(array $user): int
{
    $savedDraft = $_SESSION['onboarding_draft'] ?? null;
    if (!is_array($savedDraft) || (int) ($savedDraft['user_id'] ?? 0) !== (int) $user['id']) {
        return 0;
    }

    return max(0, min(BIZCORE_ONBOARDING_STEP_COUNT - 1, (int) ($savedDraft['highest_step'] ?? 0)));
}

function bizcore_store_onboarding_draft(array $user, array $values, int $highestStep): void
{
    $_SESSION['onboarding_draft'] = [
        'user_id' => (int) $user['id'],
        'values' => $values,
        'highest_step' => max(0, min(BIZCORE_ONBOARDING_STEP_COUNT - 1, $highestStep)),
    ];
}

function bizcore_save_onboarding_profile(
    array $user,
    array $values,
    ?string $profileImageFilename,
    string $profileImageBackend = 'local',
    int $profileImageSize = 0
): void
{
    $userId = (int) $user['id'];
    $workspaceId = (int) ($user['active_workspace_id'] ?? 0);
    if ($userId < 1 || $workspaceId < 1) {
        throw new RuntimeException('A registered workspace is required to save onboarding details.');
    }
    if (!in_array($profileImageBackend, ['local', 'r2'], true) || $profileImageSize < 0
        || ($profileImageFilename === null && $profileImageSize !== 0)) {
        throw new InvalidArgumentException('The profile image storage details are invalid.');
    }

    $database = bizcore_database();
    $workspaceStatement = $database->prepare(
        'SELECT id FROM workspaces WHERE id = ? AND owner_user_id = ?'
    );
    $workspaceStatement->execute([$workspaceId, $userId]);
    if (!$workspaceStatement->fetch()) {
        throw new RuntimeException('The current user does not own the active workspace.');
    }

    $now = gmdate('Y-m-d H:i:s');
    $optionalValue = static fn(string $key): ?string => trim((string) ($values[$key] ?? '')) ?: null;
    $profileExistsStatement = $database->prepare('SELECT user_id FROM profiles WHERE user_id = ?');
    $profileExistsStatement->execute([$userId]);
    $profileExists = $profileExistsStatement->fetchColumn() !== false;

    $database->beginTransaction();
    try {
        $database->prepare('UPDATE users SET first_name = ?, last_name = ?, updated_at = ? WHERE id = ?')
            ->execute([trim((string) $values['first_name']), trim((string) $values['last_name']), $now, $userId]);
        $database->prepare('UPDATE workspaces SET name = ? WHERE id = ? AND owner_user_id = ?')
            ->execute([trim((string) $values['company_name']), $workspaceId, $userId]);

        if ($profileExists) {
            $database->prepare(
                'UPDATE profiles
                 SET company_name = ?, company_address = ?, company_phone = ?, company_email = ?,
                     company_website = ?, social_media = ?, personal_email = ?, mobile_phone = ?,
                      profile_image_filename = ?, profile_image_storage_backend = ?, profile_image_size = ?,
                      completed_at = ?, updated_at = ?
                 WHERE user_id = ?'
            )->execute([
                trim((string) $values['company_name']),
                $optionalValue('company_address'),
                $optionalValue('company_phone'),
                strtolower(trim((string) $values['company_email'])),
                $optionalValue('company_website'),
                $optionalValue('social_media'),
                strtolower(trim((string) $values['personal_email'])),
                $optionalValue('mobile_phone'),
                $profileImageFilename,
                $profileImageBackend,
                $profileImageSize,
                $now,
                $now,
                $userId,
            ]);
        } else {
            $database->prepare(
                'INSERT INTO profiles
                    (user_id, company_name, company_address, company_phone, company_email,
                     company_website, social_media, personal_email, mobile_phone,
                     profile_image_filename, profile_image_storage_backend, profile_image_size,
                     completed_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId,
                trim((string) $values['company_name']),
                $optionalValue('company_address'),
                $optionalValue('company_phone'),
                strtolower(trim((string) $values['company_email'])),
                $optionalValue('company_website'),
                $optionalValue('social_media'),
                strtolower(trim((string) $values['personal_email'])),
                $optionalValue('mobile_phone'),
                $profileImageFilename,
                $profileImageBackend,
                $profileImageSize,
                $now,
                $now,
                $now,
            ]);
        }

        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}
