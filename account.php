<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/email.php';
require_once __DIR__ . '/lib/onboarding.php';
require_once __DIR__ . '/lib/workspace.php';
require_once __DIR__ . '/lib/storage.php';

bizcore_start_session();

$action = (string) ($_GET['action'] ?? 'login');
$page = (string) ($_GET['page'] ?? '');
if ($page === 'privacy' || $page === 'terms') {
    $action = $page;
}
$errors = [];
$message = '';
$invitationPreview = null;
$emailConfigurationWarning = bizcore_resend_configuration_warning();
$devVerificationUrl = '';
$devResetUrl = '';
$onboardingSteps = [
    ['title' => 'Company name', 'description' => 'Choose the name for your BIZCORE account.', 'optional' => false],
    ['title' => 'Company address', 'description' => 'Add your business address. You can leave this blank for now.', 'optional' => true],
    ['title' => 'Main phone', 'description' => 'Add the main phone number for your company, or skip this step.', 'optional' => true],
    ['title' => 'Company email', 'description' => 'Choose the email customers and partners should use to reach your company.', 'optional' => false],
    ['title' => 'Company website', 'description' => 'Add your company website, or skip this step.', 'optional' => true],
    ['title' => 'Social media', 'description' => 'Add social profiles for your company, or skip this step.', 'optional' => true],
    ['title' => 'Your name', 'description' => 'Confirm the name on your personal profile.', 'optional' => false],
    ['title' => 'Personal email', 'description' => 'Choose your contact email. It can be different from your login email.', 'optional' => false],
    ['title' => 'Mobile phone', 'description' => 'Add a mobile number for your personal profile.', 'optional' => false],
    ['title' => 'Profile image', 'description' => 'Add a photo so your team can recognize you, or skip and save.', 'optional' => true],
];
$onboardingUser = null;
$onboardingStep = 0;
$onboardingHighestStep = 0;
$onboardingDraft = [];

if ($action === 'accept-invitation') {
    $invitationUser = bizcore_current_user();
    if (!$invitationUser || (int) $invitationUser['id'] < 1) {
        $message = 'Sign in with the email address that received this invitation, then reopen the invitation link.';
    } else {
        $invitationPreview = bizcore_workspace_invitation_preview(
            (int) $invitationUser['id'],
            (string) ($_GET['token'] ?? '')
        );
        if (!$invitationPreview) {
            $errors[] = 'This invitation is invalid, expired, already used, or belongs to another email address.';
        }
    }
}

if ($action === 'profile-image') {
    $imageUser = bizcore_current_user();
    $imageProfile = $imageUser && (int) $imageUser['id'] > 0
        ? bizcore_onboarding_profile((int) $imageUser['id'])
        : null;
    $filename = (string) ($imageProfile['profile_image_filename'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}\.(?:jpg|png|webp)$/', $filename)) {
        http_response_code(404);
        exit;
    }

    $mimeType = false;
    if (($imageProfile['profile_image_storage_backend'] ?? 'local') === 'r2') {
        try {
            $imageContents = bizcore_storage_read_user_asset((int) $imageUser['id'], 'profile-images/' . $filename);
            $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($imageContents);
        } catch (RuntimeException $exception) {
            error_log('BIZCORE profile image R2 read failed: ' . $exception->getMessage());
            http_response_code(404);
            exit;
        }
    } else {
        $imagePath = dirname(__DIR__) . '/private/profile-images/' . $filename;
        if (!is_file($imagePath) || !is_readable($imagePath)) {
            http_response_code(404);
            exit;
        }
        $imageContents = file_get_contents($imagePath);
        $mimeType = $imageContents === false ? false : (new finfo(FILEINFO_MIME_TYPE))->buffer($imageContents);
    }
    if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . strlen($imageContents));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $imageContents;
    exit;
}

if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        http_response_code(403);
        exit('Your session expired. Please sign in and try again.');
    }
    bizcore_logout();
    header('Location: ' . bizcore_app_url('account.php?action=login'));
    exit;
}

if ($action === 'onboarding') {
    $onboardingUser = bizcore_current_user();
    if (!$onboardingUser || (int) $onboardingUser['id'] < 1) {
        header('Location: ' . bizcore_app_url('account.php?action=login'));
        exit;
    }
    if (bizcore_onboarding_is_complete($onboardingUser)) {
        header('Location: ' . bizcore_app_url('?view=dashboard'));
        exit;
    }

    $onboardingDraft = bizcore_onboarding_draft($onboardingUser);
    $onboardingHighestStep = bizcore_onboarding_highest_step($onboardingUser);
    $requestedStep = filter_var($_GET['step'] ?? 0, FILTER_VALIDATE_INT);
    $onboardingStep = $requestedStep === false
        ? 0
        : max(0, min($onboardingHighestStep, BIZCORE_ONBOARDING_STEP_COUNT - 1, $requestedStep));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        if (($_POST['action'] ?? '') === 'appearance') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Your session expired. Please reload and try again.']);
            exit;
        }
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $postAction = (string) ($_POST['action'] ?? '');
        if ($postAction === 'appearance') {
            header('Content-Type: application/json; charset=utf-8');
            $appearanceUser = bizcore_current_user();
            $appearance = (string) ($_POST['appearance'] ?? '');
            if (!$appearanceUser || (int) $appearanceUser['id'] < 1) {
                http_response_code(401);
                echo json_encode(['error' => 'Sign in to save your appearance preference.']);
                exit;
            }
            if (!in_array($appearance, ['light', 'dark', 'system'], true)) {
                http_response_code(422);
                echo json_encode(['error' => 'Choose Light, Dark, or System appearance.']);
                exit;
            }
            $preferenceDatabase = bizcore_database();
            $preferenceNow = gmdate('Y-m-d H:i:s');
            $preferenceStatement = $preferenceDatabase->prepare(
                $preferenceDatabase->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? 'INSERT INTO user_preferences (user_id, appearance, updated_at) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE appearance = VALUES(appearance), updated_at = VALUES(updated_at)'
                    : 'INSERT INTO user_preferences (user_id, appearance, updated_at) VALUES (?, ?, ?)
                       ON CONFLICT(user_id) DO UPDATE SET appearance = excluded.appearance, updated_at = excluded.updated_at'
            );
            $preferenceStatement->execute([(int) $appearanceUser['id'], $appearance, $preferenceNow]);
            echo json_encode(['saved' => true]);
            exit;
        } elseif ($postAction === 'register') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            $termsAccepted = isset($_POST['terms']);

            if ($firstName === '' || $lastName === '') {
                $errors[] = 'Enter your first and last name.';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            }
            if (strlen($password) < 8) {
                $errors[] = 'Your password must be at least 8 characters.';
            }
            if (!hash_equals($password, $confirmation)) {
                $errors[] = 'Password confirmation does not match.';
            }
            if (!$termsAccepted) {
                $errors[] = 'Accept the Terms of Service and Privacy Policy.';
            }

            if (!$errors) {
                $database = bizcore_database();
                $existing = $database->prepare('SELECT id FROM users WHERE email = ?');
                $existing->execute([strtolower($email)]);
                if ($existing->fetch()) {
                    $errors[] = 'An account already exists with that email address.';
                }
            }

            if (!$errors) {
                try {
                    $registration = bizcore_register_user($firstName, $lastName, $email, $password);
                    $sent = bizcore_send_verification_email(
                        strtolower(trim($email)),
                        $firstName,
                        $registration['token']
                    );
                    $devVerificationUrl = getenv('APP_ENV') !== 'production'
                        ? bizcore_app_url('account.php?action=verify-email&token=' . urlencode($registration['token']))
                        : '';
                    $message = $sent
                        ? 'Account created. Check your email for a verification link.'
                        : 'Account created, but the verification email could not be sent. Please try resending it.';
                    $action = 'verify';
                } catch (Throwable $exception) {
                    error_log('BIZCORE registration failed: ' . $exception->getMessage());
                    $errors[] = 'We could not create the account. Please try again.';
                }
            }
        } elseif ($postAction === 'login') {
            try {
                $authenticatedUser = bizcore_login(
                    (string) ($_POST['identifier'] ?? $_POST['email'] ?? ''),
                    (string) ($_POST['password'] ?? '')
                );
                if ((int) $authenticatedUser['id'] === 0 && $authenticatedUser['primary_role'] === 'admin') {
                    header('Location: ' . bizcore_app_url('admin.php'));
                    exit;
                }
                $destination = (int) $authenticatedUser['id'] > 0
                    && !bizcore_onboarding_is_complete($authenticatedUser)
                    ? 'account.php?action=onboarding'
                    : '?view=dashboard';
                header('Location: ' . bizcore_app_url($destination));
                exit;
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
            }
        } elseif ($postAction === 'resend-verification') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            } else {
                $database = bizcore_database();
                $statement = $database->prepare('SELECT * FROM users WHERE email = ?');
                $statement->execute([$email]);
                $user = $statement->fetch();
                if ($user && empty($user['email_verified_at'])) {
                    $token = bin2hex(random_bytes(32));
                    $now = gmdate('Y-m-d H:i:s');
                    $database->beginTransaction();
                    try {
                        $database->prepare(
                            'UPDATE email_verification_tokens SET used_at = ?
                             WHERE user_id = ? AND used_at IS NULL'
                        )->execute([$now, $user['id']]);
                        $database->prepare(
                            'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at, created_at)
                             VALUES (?, ?, ?, ?)'
                        )->execute([
                            $user['id'],
                            hash('sha256', $token),
                            gmdate('Y-m-d H:i:s', time() + 86400),
                            $now,
                        ]);
                        $database->commit();
                    } catch (Throwable $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        throw $exception;
                    }

                    $sent = bizcore_send_verification_email($email, $user['first_name'], $token);
                    $devVerificationUrl = getenv('APP_ENV') !== 'production'
                        ? bizcore_app_url('account.php?action=verify-email&token=' . urlencode($token))
                        : '';
                    $message = $sent
                        ? 'If that account needs verification, a new email has been sent.'
                        : 'If that account needs verification, try again later or contact support.';
                } else {
                    $message = 'If that account needs verification, a new email has been sent.';
                }
            }
            $action = 'verify';
        } elseif ($postAction === 'forgot-password') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $database = bizcore_database();
            $statement = $database->prepare('SELECT * FROM users WHERE email = ?');
            $statement->execute([$email]);
            $user = $statement->fetch();
            if ($user) {
                $token = bin2hex(random_bytes(32));
                $now = gmdate('Y-m-d H:i:s');
                $database->beginTransaction();
                try {
                    $database->prepare(
                        'UPDATE password_reset_tokens SET used_at = ?
                         WHERE user_id = ? AND used_at IS NULL'
                    )->execute([$now, $user['id']]);
                    $database->prepare(
                        'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, created_at)
                         VALUES (?, ?, ?, ?)'
                    )->execute([
                        $user['id'],
                        hash('sha256', $token),
                        gmdate('Y-m-d H:i:s', time() + 3600),
                        $now,
                    ]);
                    $database->commit();
                } catch (Throwable $exception) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    throw $exception;
                }

                $sent = bizcore_send_password_reset_email($email, $token);
                if (getenv('APP_ENV') !== 'production') {
                    $devResetUrl = bizcore_app_url('account.php?action=reset-password&token=' . urlencode($token));
                } elseif (!$sent) {
                    $database->prepare(
                        'UPDATE password_reset_tokens SET used_at = ? WHERE token_hash = ?'
                    )->execute([$now, hash('sha256', $token)]);
                }
            }
            $message = 'If an account exists for that email, password reset instructions have been sent.';
            $action = 'forgot-password';
        } elseif ($postAction === 'reset-password') {
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            if (strlen($password) < 8) {
                $errors[] = 'Your password must be at least 8 characters.';
            } elseif (!hash_equals($password, $confirmation)) {
                $errors[] = 'Password confirmation does not match.';
            } else {
                $database = bizcore_database();
                $hash = hash('sha256', (string) ($_POST['token'] ?? ''));
                $statement = $database->prepare(
                    'SELECT * FROM password_reset_tokens
                     WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?'
                );
                $statement->execute([$hash, gmdate('Y-m-d H:i:s')]);
                $record = $statement->fetch();
                if (!$record) {
                    $errors[] = 'This password reset link is invalid or has expired.';
                } else {
                    $now = gmdate('Y-m-d H:i:s');
                    $database->beginTransaction();
                    try {
                        $database->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
                            ->execute([password_hash($password, PASSWORD_DEFAULT), $now, $record['user_id']]);
                        $database->prepare('UPDATE password_reset_tokens SET used_at = ? WHERE id = ?')
                            ->execute([$now, $record['id']]);
                        $database->commit();
                        $message = 'Password updated successfully. You can now sign in.';
                        $action = 'login';
                    } catch (Throwable $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        throw $exception;
                    }
                }
            }
        } elseif ($postAction === 'onboarding') {
            $onboardingUser = bizcore_current_user();
            if (!$onboardingUser || (int) $onboardingUser['id'] < 1) {
                header('Location: ' . bizcore_app_url('account.php?action=login'));
                exit;
            }
            if (bizcore_onboarding_is_complete($onboardingUser)) {
                header('Location: ' . bizcore_app_url('?view=dashboard'));
                exit;
            }

            $onboardingDraft = bizcore_onboarding_draft($onboardingUser);
            $onboardingHighestStep = bizcore_onboarding_highest_step($onboardingUser);
            $postedStep = filter_var($_POST['step'] ?? null, FILTER_VALIDATE_INT);
            if ($postedStep === false || $postedStep !== $onboardingStep) {
                $errors[] = 'Your onboarding step could not be verified. Please continue from the current step.';
            } elseif ($postedStep > $onboardingHighestStep) {
                $errors[] = 'Complete each step in order.';
            } else {
                $onboardingStep = $postedStep;
                $direction = (string) ($_POST['direction'] ?? '');
                switch ($onboardingStep) {
                    case 0:
                        $onboardingDraft['company_name'] = trim((string) ($_POST['company_name'] ?? ''));
                        if ($onboardingDraft['company_name'] === '') {
                            $errors[] = 'Enter a company name.';
                        } elseif (strlen($onboardingDraft['company_name']) > 255) {
                            $errors[] = 'Company names must be 255 characters or fewer.';
                        }
                        break;
                    case 1:
                        $onboardingDraft['company_address'] = trim((string) ($_POST['company_address'] ?? ''));
                        if (strlen($onboardingDraft['company_address']) > 2000) {
                            $errors[] = 'Company addresses must be 2,000 characters or fewer.';
                        }
                        break;
                    case 2:
                        $onboardingDraft['company_phone'] = trim((string) ($_POST['company_phone'] ?? ''));
                        if (strlen($onboardingDraft['company_phone']) > 50) {
                            $errors[] = 'Phone numbers must be 50 characters or fewer.';
                        }
                        break;
                    case 3:
                        $onboardingDraft['company_email'] = isset($_POST['company_email_same_as_login'])
                            ? strtolower((string) $onboardingUser['email'])
                            : strtolower(trim((string) ($_POST['company_email'] ?? '')));
                        if (strlen($onboardingDraft['company_email']) > 255) {
                            $errors[] = 'Company email addresses must be 255 characters or fewer.';
                        } elseif (!filter_var($onboardingDraft['company_email'], FILTER_VALIDATE_EMAIL)) {
                            $errors[] = 'Enter a valid company email address.';
                        }
                        break;
                    case 4:
                        $website = trim((string) ($_POST['company_website'] ?? ''));
                        if (strlen($website) > 255) {
                            $errors[] = 'Website addresses must be 255 characters or fewer.';
                        } elseif ($website !== '') {
                            if (!preg_match('/^https?:\\/\\//i', $website)) {
                                $website = 'https://' . $website;
                            }
                            if (!filter_var($website, FILTER_VALIDATE_URL)) {
                                $errors[] = 'Enter a valid website address.';
                            }
                        }
                        $onboardingDraft['company_website'] = $website;
                        break;
                    case 5:
                        $onboardingDraft['social_media'] = trim((string) ($_POST['social_media'] ?? ''));
                        if (strlen($onboardingDraft['social_media']) > 3000) {
                            $errors[] = 'Social media links must be 3,000 characters or fewer.';
                        }
                        break;
                    case 6:
                        $onboardingDraft['first_name'] = trim((string) ($_POST['first_name'] ?? ''));
                        $onboardingDraft['last_name'] = trim((string) ($_POST['last_name'] ?? ''));
                        if ($onboardingDraft['first_name'] === '' || $onboardingDraft['last_name'] === '') {
                            $errors[] = 'Enter your first and last name.';
                        } elseif (strlen($onboardingDraft['first_name']) > 100 || strlen($onboardingDraft['last_name']) > 100) {
                            $errors[] = 'Names must be 100 characters or fewer.';
                        }
                        break;
                    case 7:
                        $onboardingDraft['personal_email'] = isset($_POST['personal_email_same_as_login'])
                            ? strtolower((string) $onboardingUser['email'])
                            : strtolower(trim((string) ($_POST['personal_email'] ?? '')));
                        if (strlen($onboardingDraft['personal_email']) > 255) {
                            $errors[] = 'Personal email addresses must be 255 characters or fewer.';
                        } elseif (!filter_var($onboardingDraft['personal_email'], FILTER_VALIDATE_EMAIL)) {
                            $errors[] = 'Enter a valid personal email address.';
                        }
                        break;
                    case 8:
                        $onboardingDraft['mobile_phone'] = trim((string) ($_POST['mobile_phone'] ?? ''));
                        if ($onboardingDraft['mobile_phone'] === '') {
                            $errors[] = 'Enter your mobile phone number.';
                        } elseif (strlen($onboardingDraft['mobile_phone']) > 50) {
                            $errors[] = 'Mobile numbers must be 50 characters or fewer.';
                        }
                        break;
                    case 9:
                        break;
                }

                if ($direction === 'back') {
                    if ($onboardingStep > 0) {
                        bizcore_store_onboarding_draft($onboardingUser, $onboardingDraft, $onboardingHighestStep);
                        header('Location: ' . bizcore_app_url('account.php?action=onboarding&step=' . ($onboardingStep - 1)));
                        exit;
                    }
                    $errors[] = 'You are already on the first onboarding step.';
                } elseif ($errors) {
                    bizcore_store_onboarding_draft($onboardingUser, $onboardingDraft, $onboardingHighestStep);
                } elseif ($direction === 'next' && $onboardingStep < BIZCORE_ONBOARDING_STEP_COUNT - 1) {
                    $onboardingHighestStep = max($onboardingHighestStep, $onboardingStep + 1);
                    bizcore_store_onboarding_draft($onboardingUser, $onboardingDraft, $onboardingHighestStep);
                    header('Location: ' . bizcore_app_url('account.php?action=onboarding&step=' . ($onboardingStep + 1)));
                    exit;
                } elseif ($direction === 'save' && $onboardingStep === BIZCORE_ONBOARDING_STEP_COUNT - 1) {
                    if (
                        trim((string) $onboardingDraft['company_name']) === ''
                        || !filter_var($onboardingDraft['company_email'], FILTER_VALIDATE_EMAIL)
                        || trim((string) $onboardingDraft['first_name']) === ''
                        || trim((string) $onboardingDraft['last_name']) === ''
                        || !filter_var($onboardingDraft['personal_email'], FILTER_VALIDATE_EMAIL)
                        || trim((string) $onboardingDraft['mobile_phone']) === ''
                    ) {
                        $errors[] = 'Complete the required company and personal details before saving.';
                    }
                    if ($onboardingHighestStep < BIZCORE_ONBOARDING_STEP_COUNT - 1) {
                        $errors[] = 'Complete each step in order before saving.';
                    }

                    $upload = $_FILES['profile_image'] ?? null;
                    $uploadExtension = null;
                    $uploadMimeType = null;
                    if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
                        if ($uploadError !== UPLOAD_ERR_OK) {
                            $errors[] = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                                ? 'The profile image must be 5 MB or smaller.'
                                : 'The profile image could not be uploaded. Please try again.';
                        } elseif ((int) ($upload['size'] ?? 0) < 1 || (int) $upload['size'] > 5 * 1024 * 1024) {
                            $errors[] = 'The profile image must be 5 MB or smaller.';
                        } elseif (!is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                            $errors[] = 'The profile image upload is invalid. Please select the image again.';
                        } else {
                            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                            $mimeType = $fileInfo->file($upload['tmp_name']);
                            $imageSize = getimagesize($upload['tmp_name']);
                            $allowedImageTypes = [
                                'image/jpeg' => 'jpg',
                                'image/png' => 'png',
                                'image/webp' => 'webp',
                            ];
                            if (
                                !is_string($mimeType)
                                || !isset($allowedImageTypes[$mimeType])
                                || $imageSize === false
                                || $imageSize[0] < 1
                                || $imageSize[1] < 1
                                || $imageSize[0] > 6000
                                || $imageSize[1] > 6000
                            ) {
                                $errors[] = 'Choose a valid JPEG, PNG, or WebP image no larger than 6,000 by 6,000 pixels.';
                            } else {
                                $uploadExtension = $allowedImageTypes[$mimeType];
                                $uploadMimeType = $mimeType;
                            }
                        }
                    }

                    if (!$errors) {
                        $profile = bizcore_onboarding_profile((int) $onboardingUser['id']);
                        $oldImageFilename = (string) ($profile['profile_image_filename'] ?? '');
                        $newImageFilename = $uploadExtension
                            ? bin2hex(random_bytes(16)) . '.' . $uploadExtension
                            : ($oldImageFilename !== '' ? $oldImageFilename : null);
                        $newImageBackend = $uploadExtension
                            ? 'r2'
                            : (string) ($profile['profile_image_storage_backend'] ?? 'local');
                        $newImageSize = $uploadExtension
                            ? (int) $upload['size']
                            : (int) ($profile['profile_image_size'] ?? 0);
                        $newImageStoredInR2 = false;

                        if ($uploadExtension) {
                            try {
                                $imageContents = file_get_contents((string) $upload['tmp_name']);
                                if ($imageContents === false) {
                                    throw new RuntimeException('Could not read the uploaded profile image.');
                                }
                                bizcore_storage_store_user_asset(
                                    (int) $onboardingUser['id'],
                                    'profile-images/' . $newImageFilename,
                                    $imageContents,
                                    (string) $uploadMimeType
                                );
                                $newImageStoredInR2 = true;
                            } catch (Throwable $exception) {
                                error_log('Could not store an onboarding profile image in R2: ' . $exception->getMessage());
                                $errors[] = str_contains($exception->getMessage(), 'Cloudflare R2 is not configured')
                                    ? $exception->getMessage()
                                    : 'The profile image could not be saved to secure cloud storage. Please try again.';
                            }
                        }

                        if (!$errors) {
                            try {
                                bizcore_save_onboarding_profile(
                                    $onboardingUser,
                                    $onboardingDraft,
                                    $newImageFilename,
                                    $newImageBackend,
                                    $newImageSize
                                );
                            } catch (Throwable $exception) {
                                if ($newImageStoredInR2) {
                                    try {
                                        bizcore_storage_delete_user_asset(
                                            (int) $onboardingUser['id'],
                                            'profile-images/' . $newImageFilename
                                        );
                                    } catch (Throwable $cleanupException) {
                                        error_log('Could not remove an uncommitted R2 profile image after onboarding failed.');
                                    }
                                }
                                throw $exception;
                            }

                            if (
                                $newImageStoredInR2
                                && preg_match('/^[a-f0-9]{32}\.(?:jpg|png|webp)$/', $oldImageFilename)
                                && $oldImageFilename !== $newImageFilename
                            ) {
                                if (($profile['profile_image_storage_backend'] ?? 'local') === 'r2') {
                                    try {
                                        bizcore_storage_delete_user_asset(
                                            (int) $onboardingUser['id'],
                                            'profile-images/' . $oldImageFilename
                                        );
                                    } catch (Throwable $cleanupException) {
                                        error_log('Could not remove the replaced R2 profile image.');
                                    }
                                } else {
                                    $oldImagePath = dirname(__DIR__) . '/private/profile-images/' . $oldImageFilename;
                                    if (is_file($oldImagePath) && !unlink($oldImagePath)) {
                                        error_log('Could not remove the replaced private profile image.');
                                    }
                                }
                            }

                            unset($_SESSION['onboarding_draft']);
                            header('Location: ' . bizcore_app_url('?view=dashboard'));
                            exit;
                        }
                    }

                    bizcore_store_onboarding_draft($onboardingUser, $onboardingDraft, $onboardingHighestStep);
                } else {
                    $errors[] = 'Choose Back, Next, or Save to continue onboarding.';
                    bizcore_store_onboarding_draft($onboardingUser, $onboardingDraft, $onboardingHighestStep);
                }
            }
        }
    }
}

if ($action === 'verify-email' && isset($_GET['token'])) {
    if (bizcore_verify_email((string) $_GET['token'])) {
        $message = 'Email verified successfully. Sign in to continue account setup.';
        $action = 'login';
    } else {
        $errors[] = 'This verification link is invalid or has expired.';
        $action = 'verify';
    }
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $action === 'onboarding' ? 'Set up your account' : ($action === 'register' ? 'Create account' : ($action === 'privacy' ? 'Privacy Policy' : ($action === 'terms' ? 'Terms of Service' : 'Sign in'))) ?> — BIZCORE</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261228-foundation">
</head>
<body class="auth-page">
    <main class="auth-layout">
        <section class="auth-brand-panel" aria-label="BIZCORE">
            <a class="brand auth-brand" href="<?= htmlspecialchars(bizcore_app_url(''), ENT_QUOTES, 'UTF-8') ?>">
                <span class="brand-word">BIZ<span>CORE</span></span>
            </a>
            <div class="auth-brand-content">
                <p class="auth-kicker"><span aria-hidden="true"></span> YOUR WORK, IN ONE PLACE</p>
                <h1>Make work flow.<br><span>Grow with confidence.</span></h1>
                <p class="auth-brand-description">Bring your team, tools, and ideas together in one workspace built for your business.</p>
                <ul class="auth-feature-list" aria-label="BIZCORE workspace benefits">
                    <li><span aria-hidden="true">✓</span> Your work, organized</li>
                    <li><span aria-hidden="true">✓</span> Your team, connected</li>
                    <li><span aria-hidden="true">✓</span> Your next step, clearer</li>
                </ul>
            </div>
        </section>

        <section class="auth-form-panel">
            <div class="auth-card">
                <?php if ($action === 'onboarding'): ?>
                    <p class="auth-eyebrow">ACCOUNT SETUP · STEP <?= $onboardingStep + 1 ?> OF <?= BIZCORE_ONBOARDING_STEP_COUNT ?><?php if ($onboardingSteps[$onboardingStep]['optional']): ?> <span class="onboarding-optional-badge">OPTIONAL</span><?php endif; ?></p>
                    <h2><?= htmlspecialchars($onboardingSteps[$onboardingStep]['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                    <p class="auth-subtitle"><?= htmlspecialchars($onboardingSteps[$onboardingStep]['description'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php elseif ($action === 'register'): ?>
                    <a class="auth-back" href="?action=login">← Back to sign in</a>
                    <p class="auth-eyebrow">CREATE YOUR ACCOUNT</p>
                    <h2>Join BIZCORE</h2>
                    <p class="auth-subtitle">Start with a 30-day Free Trial.</p>
                <?php elseif ($action === 'accept-invitation'): ?>
                    <a class="auth-back" href="?action=login">← Back to sign in</a>
                    <p class="auth-eyebrow">WORKSPACE INVITATION</p>
                    <h2>Join a workspace</h2>
                    <p class="auth-subtitle">Accept the invitation to participate as a Team Member.</p>
                <?php elseif ($action === 'verify'): ?>
                    <a class="auth-back" href="?action=login">← Back to sign in</a>
                    <p class="auth-eyebrow">VERIFY YOUR EMAIL</p>
                    <h2>Check your inbox</h2>
                    <p class="auth-subtitle">Verify your email address to continue with account setup.</p>
                <?php elseif ($action === 'logout'): ?>
                    <a class="auth-back" href="?action=login">← Back to BIZCORE</a>
                    <p class="auth-eyebrow">ACCOUNT</p>
                    <h2>Sign out?</h2>
                    <p class="auth-subtitle">You can sign in again at any time.</p>
                <?php elseif ($action === 'privacy'): ?>
                    <a class="auth-back" href="./">← Back to BIZCORE</a>
                    <p class="auth-eyebrow">LEGAL</p>
                    <h2>Privacy Policy</h2>
                    <div class="auth-policy">
                        <p>BIZCORE respects your privacy and handles account and workspace data with care.</p>
                        <p>We use the information you provide to operate your account, deliver requested services, secure the platform, and communicate essential account updates.</p>
                        <p>We do not sell personal information. We may use trusted service providers only where needed to provide BIZCORE features, subject to appropriate data protections.</p>
                        <p>You may request access to or deletion of your account information by contacting the BIZCORE support team.</p>
                    </div>
                <?php elseif ($action === 'terms'): ?>
                    <a class="auth-back" href="./">← Back to BIZCORE</a>
                    <p class="auth-eyebrow">LEGAL</p>
                    <h2>Terms of Service</h2>
                    <div class="auth-policy">
                        <p>By using BIZCORE, you agree to use the service lawfully and to protect your account credentials.</p>
                        <p>You retain ownership of the content you add to BIZCORE. You grant us permission to process that content only to provide, secure, improve, and support the service.</p>
                        <p>Subscriptions, trials, and paid features may be subject to additional billing terms presented when you purchase or upgrade a plan.</p>
                        <p>We may suspend access that violates these terms or places the security or integrity of the platform at risk.</p>
                    </div>
                <?php elseif ($action === 'forgot-password'): ?>
                    <p class="auth-eyebrow">ACCOUNT RECOVERY</p>
                    <h2>Reset your password</h2>
                    <p class="auth-subtitle">Enter your account email address.</p>
                <?php elseif ($action === 'reset-password'): ?>
                    <p class="auth-eyebrow">ACCOUNT RECOVERY</p>
                    <h2>Choose a new password</h2>
                    <p class="auth-subtitle">Use at least 8 characters.</p>
                <?php else: ?>
                    <p class="auth-eyebrow">WELCOME BACK</p>
                    <h2>Sign in to BIZCORE</h2>
                    <p class="auth-subtitle">Sign in with your email address or username.</p>
                <?php endif; ?>

                <?php if ($errors): ?>
                    <div class="auth-alert auth-alert-error" role="alert">
                        <?php foreach ($errors as $error): ?>
                            <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($message): ?>
                    <div class="auth-alert auth-alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($emailConfigurationWarning && in_array($action, ['register', 'verify', 'forgot-password', 'accept-invitation'], true)): ?>
                    <div class="auth-alert auth-alert-warning" role="status"><?= htmlspecialchars($emailConfigurationWarning, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php if ($action === 'accept-invitation'): ?>
                    <?php if ($invitationPreview): ?>
                        <div class="invitation-preview"><strong><?= htmlspecialchars($invitationPreview['workspace_name'], ENT_QUOTES, 'UTF-8') ?></strong><p>Invited by <?= htmlspecialchars((string) ($invitationPreview['inviter_name'] ?: 'a workspace Host'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($invitationPreview['email'], ENT_QUOTES, 'UTF-8') ?></p></div>
                        <form method="post" action="api.php" class="auth-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="team-invite-accept">
                            <input type="hidden" name="token" value="<?= htmlspecialchars((string) ($_GET['token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <button class="auth-submit" type="submit">Accept invitation</button>
                        </form>
                    <?php elseif (!bizcore_current_user()): ?>
                        <p class="auth-switch"><a href="?action=login">Sign in</a> or <a href="?action=register">create an account</a>, then reopen this invitation.</p>
                    <?php endif; ?>
                <?php elseif ($action === 'onboarding'): ?>
                    <div class="onboarding-progress" role="progressbar" aria-label="Onboarding progress" aria-valuemin="1" aria-valuemax="<?= BIZCORE_ONBOARDING_STEP_COUNT ?>" aria-valuenow="<?= $onboardingStep + 1 ?>">
                        <span style="width: <?= (($onboardingStep + 1) / BIZCORE_ONBOARDING_STEP_COUNT) * 100 ?>%"></span>
                    </div>
                    <form method="post" action="?action=onboarding&amp;step=<?= $onboardingStep ?>" class="auth-form onboarding-form" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="onboarding">
                        <input type="hidden" name="step" value="<?= $onboardingStep ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <?php if ($onboardingStep === 0): ?>
                            <label>Company name <span class="onboarding-hint">This becomes your account name.</span><input name="company_name" value="<?= htmlspecialchars((string) $onboardingDraft['company_name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" autocomplete="organization" required></label>
                        <?php elseif ($onboardingStep === 1): ?>
                            <label>Company address <textarea name="company_address" rows="4" maxlength="2000" autocomplete="street-address"><?= htmlspecialchars((string) $onboardingDraft['company_address'], ENT_QUOTES, 'UTF-8') ?></textarea></label>
                            <p class="onboarding-optional-note">Optional — leave blank and choose Next to skip.</p>
                        <?php elseif ($onboardingStep === 2): ?>
                            <label>Company main phone<input type="tel" name="company_phone" value="<?= htmlspecialchars((string) $onboardingDraft['company_phone'], ENT_QUOTES, 'UTF-8') ?>" maxlength="50" autocomplete="tel"></label>
                            <p class="onboarding-optional-note">Optional — leave blank and choose Next to skip.</p>
                        <?php elseif ($onboardingStep === 3): ?>
                            <label>Company email<input type="email" id="company-email" name="company_email" value="<?= htmlspecialchars((string) $onboardingDraft['company_email'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" autocomplete="email" data-login-email="<?= htmlspecialchars((string) $onboardingUser['email'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                            <label class="onboarding-check"><input type="checkbox" name="company_email_same_as_login" value="1" data-login-email-toggle="company-email" <?= strcasecmp((string) $onboardingDraft['company_email'], (string) $onboardingUser['email']) === 0 ? 'checked' : '' ?>><span>Use my login email (<?= htmlspecialchars((string) $onboardingUser['email'], ENT_QUOTES, 'UTF-8') ?>)</span></label>
                            <p class="onboarding-optional-note">Uncheck to enter a different company email.</p>
                        <?php elseif ($onboardingStep === 4): ?>
                            <label>Company website<input type="text" name="company_website" value="<?= htmlspecialchars((string) $onboardingDraft['company_website'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" inputmode="url" placeholder="https://example.com" autocomplete="url"></label>
                            <p class="onboarding-optional-note">Optional — leave blank and choose Next to skip.</p>
                        <?php elseif ($onboardingStep === 5): ?>
                            <label>Social media links <span class="onboarding-hint">Add one profile link per line.</span><textarea name="social_media" rows="4" maxlength="3000" placeholder="https://instagram.com/yourcompany"><?= htmlspecialchars((string) $onboardingDraft['social_media'], ENT_QUOTES, 'UTF-8') ?></textarea></label>
                            <p class="onboarding-optional-note">Optional — leave blank and choose Next to skip.</p>
                        <?php elseif ($onboardingStep === 6): ?>
                            <div class="auth-name-grid">
                                <label>First name<input name="first_name" value="<?= htmlspecialchars((string) $onboardingDraft['first_name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="100" autocomplete="given-name" required></label>
                                <label>Last name<input name="last_name" value="<?= htmlspecialchars((string) $onboardingDraft['last_name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="100" autocomplete="family-name" required></label>
                            </div>
                        <?php elseif ($onboardingStep === 7): ?>
                            <label>Personal email<input type="email" id="personal-email" name="personal_email" value="<?= htmlspecialchars((string) $onboardingDraft['personal_email'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" autocomplete="email" data-login-email="<?= htmlspecialchars((string) $onboardingUser['email'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                            <label class="onboarding-check"><input type="checkbox" name="personal_email_same_as_login" value="1" data-login-email-toggle="personal-email" <?= strcasecmp((string) $onboardingDraft['personal_email'], (string) $onboardingUser['email']) === 0 ? 'checked' : '' ?>><span>Use my login email (<?= htmlspecialchars((string) $onboardingUser['email'], ENT_QUOTES, 'UTF-8') ?>)</span></label>
                            <p class="onboarding-optional-note">Uncheck to enter a different personal email.</p>
                        <?php elseif ($onboardingStep === 8): ?>
                            <label>Mobile phone<input type="tel" name="mobile_phone" value="<?= htmlspecialchars((string) $onboardingDraft['mobile_phone'], ENT_QUOTES, 'UTF-8') ?>" maxlength="50" autocomplete="tel" required></label>
                        <?php else: ?>
                            <label class="onboarding-upload">Profile image<input type="file" name="profile_image" accept="image/jpeg,image/png,image/webp"></label>
                            <p class="onboarding-optional-note">Optional — JPEG, PNG, or WebP. Maximum 5 MB and 6,000 by 6,000 pixels.</p>
                        <?php endif; ?>
                        <div class="onboarding-navigation">
                            <?php if ($onboardingStep > 0): ?>
                                <button class="onboarding-back" type="submit" name="direction" value="back">← Back</button>
                            <?php else: ?>
                                <button class="onboarding-back" type="button" disabled>Back</button>
                            <?php endif; ?>
                            <button class="auth-submit onboarding-continue" type="submit" name="direction" value="<?= $onboardingStep === BIZCORE_ONBOARDING_STEP_COUNT - 1 ? 'save' : 'next' ?>">
                                <?= $onboardingStep === BIZCORE_ONBOARDING_STEP_COUNT - 1 ? 'Save' : 'Next' ?><?= $onboardingStep < BIZCORE_ONBOARDING_STEP_COUNT - 1 ? ' <span aria-hidden="true">→</span>' : '' ?>
                            </button>
                        </div>
                    </form>
                <?php elseif ($action === 'logout'): ?>
                    <form method="post" action="?action=logout" class="auth-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <button class="auth-submit" type="submit">Sign out</button>
                    </form>
                <?php elseif ($action === 'register'): ?>
                    <form method="post" class="auth-form" autocomplete="on">
                        <input type="hidden" name="action" value="register">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <div class="auth-name-grid">
                            <label>First name<input name="first_name" value="<?= htmlspecialchars((string) ($_POST['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="given-name" required></label>
                            <label>Last name<input name="last_name" value="<?= htmlspecialchars((string) ($_POST['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="family-name" required></label>
                        </div>
                        <label>Email address<input type="email" name="email" value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required></label>
                        <label>Password<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
                        <label>Confirm password<input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required></label>
                        <label class="auth-checkbox"><input type="checkbox" name="terms" <?= isset($_POST['terms']) ? 'checked' : '' ?> required><span>I accept the <a href="?page=terms">Terms of Service</a> and <a href="?page=privacy">Privacy Policy</a>.</span></label>
                        <button class="auth-submit" type="submit">Create account</button>
                    </form>
                <?php elseif ($action === 'verify'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="resend-verification">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Email address<input type="email" name="email" value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required></label>
                        <button class="auth-submit" type="submit">Resend verification email</button>
                    </form>
                    <?php if ($devVerificationUrl && getenv('APP_ENV') !== 'production'): ?>
                        <div class="auth-dev-link"><strong>Development verification link:</strong><a href="<?= htmlspecialchars($devVerificationUrl, ENT_QUOTES, 'UTF-8') ?>">Verify this account</a></div>
                    <?php endif; ?>
                <?php elseif ($action === 'forgot-password'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="forgot-password">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Email address<input type="email" name="email" autocomplete="email" required></label>
                        <button class="auth-submit" type="submit">Send reset instructions</button>
                    </form>
                    <?php if ($devResetUrl && getenv('APP_ENV') !== 'production'): ?>
                        <div class="auth-dev-link"><strong>Development password reset link:</strong><a href="<?= htmlspecialchars($devResetUrl, ENT_QUOTES, 'UTF-8') ?>">Reset password</a></div>
                    <?php endif; ?>
                <?php elseif ($action === 'reset-password'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="reset-password">
                        <input type="hidden" name="token" value="<?= htmlspecialchars((string) ($_GET['token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>New password<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
                        <label>Confirm password<input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required></label>
                        <button class="auth-submit" type="submit">Update password</button>
                    </form>
                <?php else: ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="login">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Username or email<input type="text" name="identifier" autocomplete="username" required></label>
                        <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
                        <button class="auth-submit" type="submit">Sign in</button>
                    </form>
                    <p class="auth-switch"><a href="?action=forgot-password">Forgot your password?</a></p>
                    <p class="auth-switch">Need an email verification link? <a href="?action=verify">Resend it</a></p>
                    <p class="auth-switch">New to BIZCORE? <a href="?action=register">Create an account</a></p>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <?php if ($action === 'onboarding'): ?>
        <script>
            document.querySelectorAll('[data-login-email-toggle]').forEach((toggle) => {
                const emailInput = document.getElementById(toggle.dataset.loginEmailToggle);
                const syncLoginEmail = () => {
                    emailInput.readOnly = toggle.checked;
                    if (toggle.checked) emailInput.value = emailInput.dataset.loginEmail;
                };
                toggle.addEventListener('change', syncLoginEmail);
                syncLoginEmail();
            });
        </script>
    <?php endif; ?>
</body>
</html>
