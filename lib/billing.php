<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/notifications.php';

function bizcore_billing_workspace(int $userId): int
{
    $statement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $statement->execute([$userId]);
    $workspaceId = (int) $statement->fetchColumn();
    if ($workspaceId < 1) {
        throw new RuntimeException('An active workspace is required for billing.');
    }
    return $workspaceId;
}

function bizcore_billing_require_host(int $userId, int $workspaceId): void
{
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can manage workspace billing or purchase paid applications.');
    }
}

function bizcore_billing_snapshot(int $workspaceId): array
{
    $database = bizcore_database();
    $workspaceStatement = $database->prepare('SELECT plan, trial_ends_at FROM workspaces WHERE id = ?');
    $workspaceStatement->execute([$workspaceId]);
    $workspace = $workspaceStatement->fetch();
    if (!$workspace) {
        throw new RuntimeException('The billing workspace could not be found.');
    }

    $subscriptionStatement = $database->prepare(
        "SELECT s.id AS subscription_id, s.status AS subscription_status, s.current_period_end, s.billing_interval,
                s.cancel_at_period_end, p.*
         FROM subscriptions s JOIN plans p ON p.id = s.plan_id
         WHERE s.workspace_id = ? AND s.status IN ('active', 'trialing')
         ORDER BY CASE WHEN p.plan_key = 'free_trial' THEN 1 ELSE 0 END,
                  CASE WHEN EXISTS (SELECT 1 FROM subscription_items si WHERE si.subscription_id = s.id) THEN 1 ELSE 0 END,
                  s.id DESC LIMIT 1"
    );
    $subscriptionStatement->execute([$workspaceId]);
    $subscription = $subscriptionStatement->fetch();
    $planKey = $subscription ? (string) $subscription['plan_key'] : 'free_trial';
    $planStatement = $database->prepare('SELECT * FROM plans WHERE plan_key = ? AND active = 1');
    $planStatement->execute([$planKey]);
    $plan = $planStatement->fetch();
    if (!$plan) {
        $planStatement->execute(['free_trial']);
        $plan = $planStatement->fetch();
    }
    if (!$plan) {
        throw new RuntimeException('The current membership plan is unavailable.');
    }

    $addonsStatement = $database->prepare(
        "SELECT a.allowance_kind, SUM(a.allowance_amount * si.quantity) AS allowance
         FROM subscription_items si JOIN addons a ON a.id = si.addon_id
         JOIN subscriptions s ON s.id = si.subscription_id
         WHERE s.workspace_id = ? AND s.status IN ('active', 'trialing') AND a.active = 1
         GROUP BY a.allowance_kind"
    );
    $addonsStatement->execute([$workspaceId]);
    $addons = ['seat' => 0, 'assistant_mb' => 0, 'storage_gb' => 0];
    foreach ($addonsStatement->fetchAll() as $row) {
        if (array_key_exists($row['allowance_kind'], $addons)) {
            $addons[$row['allowance_kind']] = (int) $row['allowance'];
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    $trialExpired = $planKey === 'free_trial'
        && !empty($workspace['trial_ends_at'])
        && (string) $workspace['trial_ends_at'] < $now;
    $trialEnd = $workspace['trial_ends_at'] ?: null;
    $seatLimit = (int) $plan['seat_limit'];
    return [
        'plan_key' => $planKey,
        'plan_name' => (string) $plan['name'],
        'monthly_price_minor' => (int) $plan['monthly_price_minor'],
        'yearly_price_minor' => $plan['yearly_price_minor'] === null ? null : (int) $plan['yearly_price_minor'],
        'assistant_base_mb' => (int) $plan['assistant_allowance_mb'],
        'assistant_addon_mb' => $addons['assistant_mb'],
        'assistant_total_mb' => (int) $plan['assistant_allowance_mb'] + $addons['assistant_mb'],
        'storage_base_gb' => (int) $plan['storage_limit_gb'],
        'storage_addon_gb' => $addons['storage_gb'],
        'storage_total_gb' => (int) $plan['storage_limit_gb'] + $addons['storage_gb'],
        'seat_base_limit' => $seatLimit,
        'seat_addon_count' => $addons['seat'],
        'seat_total_limit' => max(1, $seatLimit) + $addons['seat'],
        'team_member_seat_limit' => max(0, $seatLimit - 1) + $addons['seat'],
        'white_label' => (bool) $plan['white_label'],
        'support_level' => (string) $plan['support_level'],
        'paid_apps' => (bool) $plan['paid_apps'] && !$trialExpired,
        'trial_ends_at' => $trialEnd,
        'trial_expired' => $trialExpired,
        'subscription_id' => $subscription ? (int) $subscription['subscription_id'] : null,
        'subscription_status' => $subscription ? (string) $subscription['subscription_status'] : null,
        'current_period_end' => $subscription['current_period_end'] ?? $trialEnd,
        'billing_interval' => $subscription['billing_interval'] ?? 'month',
        'cancel_at_period_end' => (bool) ($subscription['cancel_at_period_end'] ?? false),
        'addons' => $addons,
    ];
}

function bizcore_billing_plans(): array
{
    return bizcore_database()->query(
        'SELECT * FROM plans WHERE active = 1 ORDER BY monthly_price_minor, id'
    )->fetchAll();
}

function bizcore_billing_addons(): array
{
    return bizcore_database()->query(
        'SELECT * FROM addons WHERE active = 1 ORDER BY allowance_kind, allowance_amount'
    )->fetchAll();
}

function bizcore_billing_config(): array
{
    $secret = trim((string) getenv('STRIPE_SECRET_KEY'));
    $webhook = trim((string) getenv('STRIPE_WEBHOOK_SECRET'));
    $publishable = trim((string) getenv('STRIPE_PUBLISHABLE_KEY'));
    $liveAllowed = filter_var(getenv('STRIPE_ALLOW_LIVE_MODE') ?: 'false', FILTER_VALIDATE_BOOLEAN);
    $testKey = str_starts_with($secret, 'sk_test_');
    $liveKey = str_starts_with($secret, 'sk_live_');
    return [
        'configured' => $secret !== '' && $publishable !== '' && $webhook !== ''
            && ($testKey || ($liveKey && $liveAllowed)),
        'secret_key' => $secret,
        'publishable_key' => $publishable,
        'webhook_secret' => $webhook,
        'live_allowed' => $liveAllowed,
        'test_mode' => $testKey,
    ];
}

function bizcore_billing_stripe_client(): \Stripe\StripeClient
{
    $config = bizcore_billing_config();
    if (!$config['configured']) {
        throw new RuntimeException(
            'Stripe is not configured for test mode. Set STRIPE_SECRET_KEY, STRIPE_PUBLISHABLE_KEY, and STRIPE_WEBHOOK_SECRET.'
        );
    }
    if (!class_exists(\Stripe\StripeClient::class)) {
        throw new RuntimeException('The Stripe PHP SDK is missing. Run Composer install before enabling billing.');
    }
    return new \Stripe\StripeClient($config['secret_key']);
}

function bizcore_billing_verify_webhook(string $payload, string $signature): array
{
    $secret = bizcore_billing_config()['webhook_secret'];
    if ($secret === '' || !class_exists(\Stripe\Webhook::class)) {
        throw new RuntimeException('Stripe webhook verification is not configured.');
    }
    try {
        return \Stripe\Webhook::constructEvent($payload, $signature, $secret)->toArray();
    } catch (\Stripe\Exception\SignatureVerificationException | UnexpectedValueException $exception) {
        throw new InvalidArgumentException('Invalid Stripe webhook signature or payload.', 0, $exception);
    }
}

function bizcore_billing_customer_id(int $workspaceId, \Stripe\StripeClient $stripe): string
{
    $database = bizcore_database();
    $statement = $database->prepare('SELECT stripe_customer_id FROM workspace_billing_profiles WHERE workspace_id = ?');
    $statement->execute([$workspaceId]);
    $customerId = (string) ($statement->fetchColumn() ?: '');
    if ($customerId !== '') {
        return $customerId;
    }

    $workspace = $database->prepare(
        'SELECT w.name, u.email FROM workspaces w JOIN users u ON u.id = w.owner_user_id WHERE w.id = ?'
    );
    $workspace->execute([$workspaceId]);
    $details = $workspace->fetch();
    if (!$details) {
        throw new RuntimeException('The workspace owner could not be found.');
    }
    $customer = $stripe->customers->create([
        'name' => (string) $details['name'],
        'email' => (string) $details['email'],
        'metadata' => ['bizcore_workspace_id' => (string) $workspaceId],
    ], ['idempotency_key' => 'bizcore-customer-' . $workspaceId]);
    $customerId = (string) $customer->id;
    $now = gmdate('Y-m-d H:i:s');
    $upsert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO workspace_billing_profiles (workspace_id, stripe_customer_id, created_at, updated_at)
               VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE stripe_customer_id = VALUES(stripe_customer_id), updated_at = VALUES(updated_at)'
            : 'INSERT INTO workspace_billing_profiles (workspace_id, stripe_customer_id, created_at, updated_at)
               VALUES (?, ?, ?, ?) ON CONFLICT(workspace_id) DO UPDATE SET stripe_customer_id = excluded.stripe_customer_id, updated_at = excluded.updated_at'
    );
    $upsert->execute([$workspaceId, $customerId, $now, $now]);
    return $customerId;
}

function bizcore_billing_catalog_price(\Stripe\StripeClient $stripe, string $kind, string $key, string $interval): string
{
    $catalog = match ($kind) {
        'plan' => [
            'table' => 'plans', 'key_column' => 'plan_key', 'product_column' => 'stripe_product_id',
            'price_column' => $interval === 'year' ? 'stripe_price_yearly_id' : 'stripe_price_monthly_id',
            'name_column' => 'name', 'amount_column' => $interval === 'year' ? 'yearly_price_minor' : 'monthly_price_minor',
        ],
        'addon' => [
            'table' => 'addons', 'key_column' => 'addon_key', 'product_column' => 'stripe_product_id',
            'price_column' => $interval === 'year' ? 'stripe_price_yearly_id' : 'stripe_price_monthly_id',
            'name_column' => 'name', 'amount_column' => $interval === 'year' ? 'yearly_price_minor' : 'monthly_price_minor',
        ],
        'app' => [
            'table' => 'applications', 'key_column' => 'app_key', 'product_column' => 'stripe_product_id',
            'price_column' => 'stripe_price_monthly_id', 'name_column' => 'name', 'amount_column' => 'price_minor',
        ],
        default => throw new InvalidArgumentException('Choose a supported Stripe catalog item.'),
    };
    if ($kind === 'app' && $interval !== 'month') {
        throw new InvalidArgumentException('AppZone application subscriptions are billed monthly.');
    }

    $database = bizcore_database();
    $select = $database->prepare(
        'SELECT ' . $catalog['name_column'] . ', ' . $catalog['product_column'] . ', ' . $catalog['price_column']
        . ', ' . $catalog['amount_column'] . ' FROM ' . $catalog['table'] . ' WHERE ' . $catalog['key_column'] . ' = ?'
    );
    $select->execute([$key]);
    $item = $select->fetch();
    if (!$item || (int) $item[$catalog['amount_column']] < 1) {
        throw new InvalidArgumentException('That Stripe catalog item is unavailable.');
    }
    $productId = (string) ($item[$catalog['product_column']] ?? '');
    if ($productId === '') {
        $product = $stripe->products->create([
            'name' => (string) $item['name'],
            'metadata' => ['bizcore_type' => $kind, 'bizcore_key' => $key],
        ], ['idempotency_key' => 'bizcore-product-' . $kind . '-' . $key]);
        $productId = (string) $product->id;
        $database->prepare(
            'UPDATE ' . $catalog['table'] . ' SET ' . $catalog['product_column'] . ' = ? WHERE '
            . $catalog['key_column'] . ' = ? AND (' . $catalog['product_column'] . ' IS NULL OR ' . $catalog['product_column'] . ' = "")'
        )->execute([$productId, $key]);
        $select->execute([$key]);
        $item = $select->fetch();
        $productId = (string) ($item[$catalog['product_column']] ?: $productId);
    }

    $priceId = (string) ($item[$catalog['price_column']] ?? '');
    if ($priceId === '') {
        $price = $stripe->prices->create([
            'currency' => 'usd',
            'unit_amount' => (int) $item[$catalog['amount_column']],
            'recurring' => ['interval' => $interval],
            'product' => $productId,
            'metadata' => ['bizcore_type' => $kind, 'bizcore_key' => $key],
        ], ['idempotency_key' => 'bizcore-price-' . $kind . '-' . $key . '-' . $interval]);
        $priceId = (string) $price->id;
        $database->prepare(
            'UPDATE ' . $catalog['table'] . ' SET ' . $catalog['price_column'] . ' = ? WHERE '
            . $catalog['key_column'] . ' = ? AND (' . $catalog['price_column'] . ' IS NULL OR ' . $catalog['price_column'] . ' = "")'
        )->execute([$priceId, $key]);
        $select->execute([$key]);
        $item = $select->fetch();
        $priceId = (string) ($item[$catalog['price_column']] ?: $priceId);
    }
    return $priceId;
}

function bizcore_billing_change_plan(int $userId, string $planKey, string $interval): void
{
    if (!in_array($interval, ['month', 'year'], true)) {
        throw new InvalidArgumentException('Choose monthly or annual billing.');
    }
    $workspaceId = bizcore_billing_workspace($userId);
    bizcore_billing_require_host($userId, $workspaceId);
    $snapshot = bizcore_billing_snapshot($workspaceId);
    if ($snapshot['subscription_id'] === null || $snapshot['plan_key'] === 'free_trial') {
        throw new RuntimeException('Choose a membership plan through Checkout first.');
    }
    if ($snapshot['cancel_at_period_end']) {
        throw new RuntimeException('Restore the current subscription in Stripe before changing plans.');
    }
    $planStatement = bizcore_database()->prepare('SELECT * FROM plans WHERE plan_key = ? AND active = 1 AND plan_key <> "free_trial"');
    $planStatement->execute([$planKey]);
    $plan = $planStatement->fetch();
    if (!$plan || (int) ($interval === 'year' ? $plan['yearly_price_minor'] : $plan['monthly_price_minor']) < 1) {
        throw new InvalidArgumentException('Choose an active membership plan and billing cycle.');
    }
    $seatsInUse = bizcore_database()->prepare(
        'SELECT
            (SELECT COUNT(*) FROM workspace_members
             WHERE workspace_id = ? AND role = "team_member" AND joined_at IS NOT NULL)
            + (SELECT COUNT(*) FROM invitations
               WHERE workspace_id = ? AND accepted_at IS NULL AND expires_at > ?)'
    );
    $seatsInUse->execute([$workspaceId, $workspaceId, gmdate('Y-m-d H:i:s')]);
    $newTeamSeatLimit = max(0, (int) $plan['seat_limit'] - 1) + (int) $snapshot['seat_addon_count'];
    if ((int) $seatsInUse->fetchColumn() > $newTeamSeatLimit) {
        throw new RuntimeException('This plan has too few seats for current Team Members and pending invitations. Remove members or add seats first.');
    }

    $database = bizcore_database();
    $subscription = $database->prepare(
        'SELECT id, provider_subscription_id FROM subscriptions
         WHERE id = ? AND workspace_id = ? AND provider = "stripe" AND status IN ("active", "trialing")'
    );
    $subscription->execute([(int) $snapshot['subscription_id'], $workspaceId]);
    $current = $subscription->fetch();
    if (!$current || (string) $current['provider_subscription_id'] === '') {
        throw new RuntimeException('The active Stripe membership subscription could not be found.');
    }
    $stripe = bizcore_billing_stripe_client();
    $priceId = bizcore_billing_catalog_price($stripe, 'plan', $planKey, $interval);
    $remote = $stripe->subscriptions->retrieve((string) $current['provider_subscription_id'], []);
    $items = $remote->items->data ?? [];
    if ($items === []) {
        throw new RuntimeException('Stripe returned no subscription item to update.');
    }
    $remoteItem = $items[0];
    if ((string) ($remoteItem->price->id ?? '') === $priceId) {
        throw new InvalidArgumentException('That membership plan and billing cycle are already active.');
    }
    $metadata = [
        'workspace_id' => (string) $workspaceId,
        'initiated_by' => (string) $userId,
        'purchase_type' => 'plan',
        'billing_interval' => $interval,
        'plan_key' => $planKey,
    ];
    $updated = $stripe->subscriptions->update((string) $current['provider_subscription_id'], [
        'items' => [['id' => (string) $remoteItem->id, 'price' => $priceId]],
        'proration_behavior' => 'create_prorations',
        'payment_behavior' => 'error_if_incomplete',
        'metadata' => $metadata,
    ]);

    $now = gmdate('Y-m-d H:i:s');
    $periodEnd = isset($updated->current_period_end)
        ? gmdate('Y-m-d H:i:s', (int) $updated->current_period_end)
        : null;
    $database->beginTransaction();
    try {
        $database->prepare('UPDATE subscriptions SET plan_id = ?, status = ?, billing_interval = ?, current_period_end = ?, updated_at = ? WHERE id = ? AND workspace_id = ?')
            ->execute([(int) $plan['id'], (string) $updated->status, $interval, $periodEnd, $now, (int) $current['id'], $workspaceId]);
        $database->prepare('UPDATE workspaces SET plan = ?, updated_at = ? WHERE id = ?')
            ->execute([$planKey, $now, $workspaceId]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function bizcore_billing_checkout(int $userId, string $kind, string $key, string $interval, int $requestId = 0): string
{
    if (!in_array($interval, ['month', 'year'], true)) {
        throw new InvalidArgumentException('Choose monthly or annual billing.');
    }
    $workspaceId = bizcore_billing_workspace($userId);
    bizcore_billing_require_host($userId, $workspaceId);
    $snapshot = bizcore_billing_snapshot($workspaceId);
    if ($snapshot['trial_expired'] && $kind !== 'plan') {
        throw new RuntimeException('Your trial has ended. Choose a paid membership plan before buying add-ons or applications.');
    }
    if ($kind === 'app' && $interval !== 'month') {
        throw new InvalidArgumentException('AppZone application subscriptions are billed monthly.');
    }

    $database = bizcore_database();
    if ($kind === 'plan' && $snapshot['subscription_id'] !== null && !$snapshot['trial_expired']) {
        throw new RuntimeException('Use the active membership plan change action instead of starting a second subscription.');
    }
    $metadata = [
        'workspace_id' => (string) $workspaceId,
        'initiated_by' => (string) $userId,
        'purchase_type' => $kind,
        'billing_interval' => $interval,
    ];
    if ($kind === 'plan') {
        $statement = $database->prepare('SELECT * FROM plans WHERE plan_key = ? AND active = 1 AND plan_key <> "free_trial"');
        $statement->execute([$key]);
        $item = $statement->fetch();
        $metadata['plan_key'] = $key;
        $name = $item ? (string) $item['name'] . ' membership' : '';
        $amount = $item ? (int) ($interval === 'month' ? $item['monthly_price_minor'] : $item['yearly_price_minor']) : 0;
        if (!$item || $amount < 1) {
            throw new InvalidArgumentException('Choose an active paid membership plan.');
        }
    } elseif ($kind === 'addon') {
        $statement = $database->prepare('SELECT * FROM addons WHERE addon_key = ? AND active = 1');
        $statement->execute([$key]);
        $item = $statement->fetch();
        $metadata['addon_key'] = $key;
        $name = $item ? (string) $item['name'] : '';
        $amount = $item ? (int) ($interval === 'month' ? $item['monthly_price_minor'] : $item['yearly_price_minor']) : 0;
        if (!$item || $amount < 1 || !$snapshot['paid_apps']) {
            throw new RuntimeException('A paid membership is required to add recurring allowances.');
        }
    } elseif ($kind === 'app') {
        if (!$snapshot['paid_apps']) {
            throw new RuntimeException('Upgrade your membership to purchase paid AppZone applications.');
        }
        $statement = $database->prepare(
            'SELECT * FROM applications WHERE app_key = ? AND mandatory = 0 AND is_active = 1 AND approved = 1'
        );
        $statement->execute([$key]);
        $item = $statement->fetch();
        if (!$item || (int) $item['price_minor'] < 1) {
            throw new InvalidArgumentException('Choose an active paid AppZone application.');
        }
        $activeSubscription = $database->prepare(
            'SELECT 1 FROM application_subscriptions WHERE workspace_id = ? AND application_id = ? AND status IN ("active", "trialing", "past_due")'
        );
        $activeSubscription->execute([$workspaceId, (int) $item['id']]);
        if ($activeSubscription->fetchColumn()) {
            throw new RuntimeException('This workspace already has an active subscription for that AppZone application.');
        }
        $name = (string) $item['name'] . ' application subscription';
        $amount = (int) $item['price_minor'];
        $metadata['app_key'] = $key;
        $metadata['application_id'] = (string) $item['id'];
        if ($requestId > 0) {
            $request = $database->prepare(
                'SELECT id, status, checkout_session_id FROM application_requests WHERE id = ? AND workspace_id = ? AND application_id = ?
                 AND status IN ("pending", "checkout_pending")'
            );
            $request->execute([$requestId, $workspaceId, (int) $item['id']]);
            $requestData = $request->fetch();
            if (!$requestData) {
                throw new RuntimeException('That application request is no longer available.');
            }
            if ($requestData['status'] === 'checkout_pending' && !empty($requestData['checkout_session_id'])) {
                throw new RuntimeException('A Stripe checkout is already open for this request. Finish or cancel it before starting another.');
            }
            $metadata['request_id'] = (string) $requestId;
        }
    } else {
        throw new InvalidArgumentException('Choose a supported subscription type.');
    }

    $stripe = bizcore_billing_stripe_client();
    $priceId = bizcore_billing_catalog_price($stripe, $kind, $key, $interval);
    $customerId = bizcore_billing_customer_id($workspaceId, $stripe);
    $successUrl = bizcore_app_url('index.php?view=billing&checkout=processing');
    $cancelUrl = bizcore_app_url('index.php?view=' . ($kind === 'app' ? 'appzone&app=' . rawurlencode($key) : 'billing') . '&checkout=cancelled');
    if ($requestId > 0) {
        $database->beginTransaction();
    }
    try {
        if ($requestId > 0) {
            $lock = $database->prepare(
                'SELECT status FROM application_requests WHERE id = ? AND workspace_id = ? AND application_id = ?'
                . ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')
            );
            $lock->execute([$requestId, $workspaceId, (int) $metadata['application_id']]);
            if ($lock->fetchColumn() !== 'pending') {
                throw new RuntimeException('That application request is no longer available for checkout.');
            }
        }
        $session = $stripe->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $customerId,
            'client_reference_id' => (string) $workspaceId,
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            'metadata' => $metadata,
            'subscription_data' => ['metadata' => $metadata],
            'success_url' => $successUrl . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
        ], ['idempotency_key' => 'bizcore-checkout-' . bin2hex(random_bytes(16))]);
        if ($requestId > 0) {
            $update = $database->prepare(
                'UPDATE application_requests SET status = "checkout_pending", checkout_session_id = ?, updated_at = ?
                 WHERE id = ? AND workspace_id = ? AND status = "pending"'
            );
            $update->execute([(string) $session->id, gmdate('Y-m-d H:i:s'), $requestId, $workspaceId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('That application request changed while Checkout was being created.');
            }
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($requestId > 0 && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    return (string) $session->url;
}

function bizcore_billing_portal(int $userId): string
{
    $workspaceId = bizcore_billing_workspace($userId);
    bizcore_billing_require_host($userId, $workspaceId);
    $stripe = bizcore_billing_stripe_client();
    $customerId = bizcore_billing_customer_id($workspaceId, $stripe);
    $portal = $stripe->billingPortal->sessions->create([
        'customer' => $customerId,
        'return_url' => bizcore_app_url('index.php?view=billing'),
    ]);
    return (string) $portal->url;
}

function bizcore_billing_cancel_subscription(int $userId, int $subscriptionId): void
{
    $workspaceId = bizcore_billing_workspace($userId);
    bizcore_billing_require_host($userId, $workspaceId);
    $statement = bizcore_database()->prepare(
        'SELECT provider_subscription_id FROM subscriptions
         WHERE id = ? AND workspace_id = ? AND provider = "stripe" AND status = "active"'
    );
    $statement->execute([$subscriptionId, $workspaceId]);
    $providerId = (string) $statement->fetchColumn();
    if ($providerId === '') {
        throw new RuntimeException('That active subscription could not be found.');
    }
    bizcore_billing_stripe_client()->subscriptions->update($providerId, ['cancel_at_period_end' => true]);
}

function bizcore_billing_cancel_application_subscription(int $userId, int $applicationSubscriptionId): void
{
    $workspaceId = bizcore_billing_workspace($userId);
    bizcore_billing_require_host($userId, $workspaceId);
    $statement = bizcore_database()->prepare(
        'SELECT stripe_subscription_id FROM application_subscriptions
         WHERE id = ? AND workspace_id = ? AND status IN ("active", "trialing", "past_due")'
    );
    $statement->execute([$applicationSubscriptionId, $workspaceId]);
    $providerId = (string) $statement->fetchColumn();
    if ($providerId === '') {
        throw new RuntimeException('That active AppZone subscription could not be found.');
    }
    bizcore_billing_stripe_client()->subscriptions->update($providerId, ['cancel_at_period_end' => true]);
}

function bizcore_billing_write_payment(int $workspaceId, ?int $subscriptionId, string $paymentId, int $amount, string $currency, string $status, array $metadata): void
{
    if ($paymentId === '') {
        return;
    }
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $insert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO payments (workspace_id, subscription_id, provider, provider_payment_id, amount_minor, currency, status, metadata, created_at, updated_at)
               VALUES (?, ?, "stripe", ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), metadata = VALUES(metadata), updated_at = VALUES(updated_at)'
            : 'INSERT INTO payments (workspace_id, subscription_id, provider, provider_payment_id, amount_minor, currency, status, metadata, created_at, updated_at)
               VALUES (?, ?, "stripe", ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(provider, provider_payment_id) DO UPDATE SET status = excluded.status, metadata = excluded.metadata, updated_at = excluded.updated_at'
    );
    $insert->execute([
        $workspaceId,
        $subscriptionId,
        $paymentId,
        max(0, $amount),
        strtoupper(substr($currency ?: 'usd', 0, 3)),
        $status,
        json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        $now,
        $now,
    ]);
}

function bizcore_billing_active_plan_id(int $workspaceId): int
{
    $statement = bizcore_database()->prepare(
        "SELECT p.id FROM subscriptions s JOIN plans p ON p.id = s.plan_id
         WHERE s.workspace_id = ? AND s.status IN ('active', 'trialing') AND p.plan_key <> 'free_trial'
         ORDER BY s.id DESC LIMIT 1"
    );
    $statement->execute([$workspaceId]);
    $planId = (int) $statement->fetchColumn();
    if ($planId > 0) {
        return $planId;
    }
    $fallback = bizcore_database()->query('SELECT id FROM plans WHERE plan_key = "free_trial"')->fetchColumn();
    return (int) $fallback;
}

function bizcore_billing_apply_checkout(array $session): void
{
    if (($session['mode'] ?? '') !== 'subscription'
        || !in_array((string) ($session['payment_status'] ?? ''), ['paid', 'no_payment_required'], true)) {
        return;
    }
    $metadata = $session['metadata'] ?? [];
    if (is_object($metadata)) {
        $metadata = $metadata->toArray();
    }
    if (!is_array($metadata)) {
        throw new RuntimeException('Stripe checkout metadata is invalid.');
    }
    $workspaceId = (int) ($metadata['workspace_id'] ?? 0);
    $subscriptionId = (string) ($session['subscription'] ?? '');
    $customerId = (string) ($session['customer'] ?? '');
    $kind = (string) ($metadata['purchase_type'] ?? '');
    if ($workspaceId < 1 || $subscriptionId === '' || $customerId === '') {
        throw new RuntimeException('Stripe checkout is missing its workspace subscription details.');
    }

    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $profileUpsert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO workspace_billing_profiles (workspace_id, stripe_customer_id, created_at, updated_at)
               VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE stripe_customer_id = VALUES(stripe_customer_id), updated_at = VALUES(updated_at)'
            : 'INSERT INTO workspace_billing_profiles (workspace_id, stripe_customer_id, created_at, updated_at)
               VALUES (?, ?, ?, ?) ON CONFLICT(workspace_id) DO UPDATE SET stripe_customer_id = excluded.stripe_customer_id, updated_at = excluded.updated_at'
    );
    $profileUpsert->execute([$workspaceId, $customerId, $now, $now]);

    $localSubscriptionId = null;
    if ($kind === 'plan') {
        $planKey = (string) ($metadata['plan_key'] ?? '');
        $planStatement = $database->prepare('SELECT id FROM plans WHERE plan_key = ? AND active = 1');
        $planStatement->execute([$planKey]);
        $planId = (int) $planStatement->fetchColumn();
        if ($planId < 1 || $planKey === 'free_trial') {
            throw new RuntimeException('The purchased membership plan is unavailable.');
        }
        $database->prepare(
            'UPDATE subscriptions SET status = "replaced", updated_at = ?
             WHERE workspace_id = ? AND provider = "stripe" AND status IN ("active", "trialing")
               AND provider_subscription_id <> ?'
        )->execute([$now, $workspaceId, $subscriptionId]);
        $database->prepare(
            'UPDATE workspaces SET plan = ?, trial_ends_at = NULL WHERE id = ?'
        )->execute([$planKey, $workspaceId]);
        $parentPlanId = $planId;
    } else {
        $parentPlanId = bizcore_billing_active_plan_id($workspaceId);
    }

    $interval = (string) ($metadata['billing_interval'] ?? 'month');
    $amount = 0;
    if ($kind === 'plan') {
        $price = $database->prepare('SELECT monthly_price_minor, yearly_price_minor FROM plans WHERE id = ?');
        $price->execute([$parentPlanId]);
        $row = $price->fetch();
        $amount = (int) ($interval === 'year' ? $row['yearly_price_minor'] : $row['monthly_price_minor']);
    } elseif ($kind === 'addon') {
        $addon = $database->prepare('SELECT id, monthly_price_minor, yearly_price_minor FROM addons WHERE addon_key = ? AND active = 1');
        $addon->execute([(string) ($metadata['addon_key'] ?? '')]);
        $row = $addon->fetch();
        if (!$row) {
            throw new RuntimeException('The purchased recurring add-on is unavailable.');
        }
        $amount = (int) ($interval === 'year' ? $row['yearly_price_minor'] : $row['monthly_price_minor']);
    } elseif ($kind === 'app') {
        $appId = (int) ($metadata['application_id'] ?? 0);
        $app = $database->prepare('SELECT id, price_minor, name FROM applications WHERE id = ? AND mandatory = 0 AND approved = 1');
        $app->execute([$appId]);
        $application = $app->fetch();
        if (!$application) {
            throw new RuntimeException('The purchased AppZone application is unavailable.');
        }
        $amount = (int) $application['price_minor'];
        $requestId = (int) ($metadata['request_id'] ?? 0);
        $database->prepare(
            $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'INSERT INTO application_subscriptions
                    (workspace_id, application_id, request_id, stripe_subscription_id, status, current_period_end, created_at, updated_at)
                 VALUES (?, ?, ?, ?, "active", ?, ?, ?)
                 ON DUPLICATE KEY UPDATE stripe_subscription_id = VALUES(stripe_subscription_id),
                    request_id = VALUES(request_id), status = "active", current_period_end = VALUES(current_period_end),
                    updated_at = VALUES(updated_at)'
                : 'INSERT INTO application_subscriptions
                    (workspace_id, application_id, request_id, stripe_subscription_id, status, current_period_end, created_at, updated_at)
                 VALUES (?, ?, ?, ?, "active", ?, ?, ?)
                 ON CONFLICT(workspace_id, application_id) DO UPDATE SET request_id = excluded.request_id,
                    stripe_subscription_id = excluded.stripe_subscription_id, status = "active",
                    current_period_end = excluded.current_period_end, updated_at = excluded.updated_at'
        )->execute([
            $workspaceId,
            $appId,
            $requestId > 0 ? $requestId : null,
            $subscriptionId,
            isset($session['current_period_end']) ? gmdate('Y-m-d H:i:s', (int) $session['current_period_end']) : null,
            $now,
            $now,
        ]);
        $database->prepare(
            'INSERT ' . ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'IGNORE ' : 'OR IGNORE ')
            . 'INTO application_installations (workspace_id, application_id, installed_by, installed_at)
               VALUES (?, ?, ?, ?)'
        )->execute([$workspaceId, $appId, (int) ($metadata['initiated_by'] ?? 0), $now]);
        if ($requestId > 0) {
            $database->prepare(
                'UPDATE application_requests SET status = "approved", checkout_session_id = NULL, reviewed_at = ?, updated_at = ?
                 WHERE id = ? AND workspace_id = ?'
            )->execute([$now, $now, $requestId, $workspaceId]);
            $requester = $database->prepare('SELECT requested_by FROM application_requests WHERE id = ?');
            $requester->execute([$requestId]);
            $requesterId = (int) $requester->fetchColumn();
            if ($requesterId > 0) {
                bizcore_create_notification(
                    $requesterId,
                    'workspace',
                    'App request purchased',
                    'Your Host purchased ' . (string) $application['name'] . ' for the workspace.',
                    'index.php?view=apps'
                );
            }
        }
        $hosts = $database->prepare(
            'SELECT user_id FROM workspace_members WHERE workspace_id = ? AND role = "host" AND joined_at IS NOT NULL'
        );
        $hosts->execute([$workspaceId]);
        foreach ($hosts->fetchAll(PDO::FETCH_COLUMN) as $hostId) {
            bizcore_create_notification(
                (int) $hostId,
                'billing',
                'Application subscription active',
                (string) $application['name'] . ' is now available in your Apps library.',
                'index.php?view=apps'
            );
        }
    } elseif ($kind === 'addon') {
        $addonStatement = $database->prepare('SELECT * FROM addons WHERE addon_key = ? AND active = 1');
        $addonStatement->execute([(string) ($metadata['addon_key'] ?? '')]);
        $addon = $addonStatement->fetch();
        $database->prepare(
            'INSERT INTO subscriptions (workspace_id, plan_id, status, provider, provider_subscription_id,
                provider_customer_id, starts_at, current_period_end, billing_interval, cancel_at_period_end, created_at, updated_at)
             VALUES (?, ?, "active", "stripe", ?, ?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            $workspaceId,
            $parentPlanId,
            $subscriptionId,
            $customerId,
            $now,
            isset($session['current_period_end']) ? gmdate('Y-m-d H:i:s', (int) $session['current_period_end']) : null,
            $interval,
            $now,
            $now,
        ]);
        $localSubscriptionId = (int) $database->lastInsertId();
        $database->prepare(
            'INSERT INTO subscription_items
                (subscription_id, addon_id, item_key, quantity, unit_price_minor, created_at, updated_at)
             VALUES (?, ?, ?, 1, ?, ?, ?)'
        )->execute([
            $localSubscriptionId,
            (int) $addon['id'],
            (string) $addon['addon_key'],
            $amount,
            $now,
            $now,
        ]);
        $subscriptionItemId = (int) $database->lastInsertId();
        if ($addon['allowance_kind'] === 'storage_gb') {
            $bytes = (int) $addon['allowance_amount'] * 1024 * 1024 * 1024;
            $database->prepare(
                'INSERT INTO workspace_storage_addons (workspace_id, subscription_item_id, additional_bytes, active, created_at)
                 VALUES (?, ?, ?, 1, ?)'
            )->execute([$workspaceId, $subscriptionItemId, $bytes, $now]);
        }
    } elseif ($kind === 'plan') {
        $database->prepare(
            'INSERT INTO subscriptions (workspace_id, plan_id, status, provider, provider_subscription_id,
                provider_customer_id, starts_at, current_period_end, billing_interval, cancel_at_period_end, created_at, updated_at)
             VALUES (?, ?, "active", "stripe", ?, ?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            $workspaceId,
            $parentPlanId,
            $subscriptionId,
            $customerId,
            $now,
            isset($session['current_period_end']) ? gmdate('Y-m-d H:i:s', (int) $session['current_period_end']) : null,
            $interval,
            $now,
            $now,
        ]);
        $localSubscriptionId = (int) $database->lastInsertId();
    } else {
        throw new RuntimeException('The Stripe subscription type is not supported.');
    }

    $invoice = $session['invoice'] ?? null;
    $paymentId = is_string($invoice) ? $invoice : (string) ($session['id'] ?? '');
    bizcore_billing_write_payment(
        $workspaceId,
        $localSubscriptionId,
        $paymentId,
        (int) ($session['amount_total'] ?? $amount),
        (string) ($session['currency'] ?? 'usd'),
        'succeeded',
        ['checkout_session_id' => (string) ($session['id'] ?? ''), 'purchase_type' => $kind]
    );
    if ($kind !== 'app') {
        $hosts = $database->prepare(
            'SELECT user_id FROM workspace_members WHERE workspace_id = ? AND role = "host" AND joined_at IS NOT NULL'
        );
        $hosts->execute([$workspaceId]);
        $purchaseLabel = $kind === 'plan' ? 'Membership activated' : 'Allowance add-on activated';
        foreach ($hosts->fetchAll(PDO::FETCH_COLUMN) as $hostId) {
            bizcore_create_notification(
                (int) $hostId,
                'billing',
                $purchaseLabel,
                $name . ' is now active with ' . ($interval === 'year' ? 'annual' : 'monthly') . ' billing.',
                'index.php?view=billing'
            );
        }
    }
}

function bizcore_billing_handle_stripe_event(array $event): void
{
    $eventId = (string) ($event['id'] ?? '');
    $eventType = (string) ($event['type'] ?? '');
    $object = $event['data']['object'] ?? [];
    if ($eventId === '' || $eventType === '' || !is_array($object)) {
        throw new RuntimeException('The Stripe webhook event payload is invalid.');
    }
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        $insert = $database->prepare(
            $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'INSERT IGNORE INTO stripe_webhook_events (event_id, event_type, processing_status, received_at)
                   VALUES (?, ?, "received", ?)'
                : 'INSERT OR IGNORE INTO stripe_webhook_events (event_id, event_type, processing_status, received_at)
                   VALUES (?, ?, "received", ?)'
        );
        $insert->execute([$eventId, $eventType, $now]);
        $status = $database->prepare('SELECT processing_status FROM stripe_webhook_events WHERE event_id = ?');
        $status->execute([$eventId]);
        if ($status->fetchColumn() === 'processed') {
            $database->commit();
            return;
        }

        if ($eventType === 'checkout.session.completed' || $eventType === 'checkout.session.async_payment_succeeded') {
            bizcore_billing_apply_checkout($object);
        } elseif (str_starts_with($eventType, 'customer.subscription.')) {
            $providerId = (string) ($object['id'] ?? '');
            $providerStatus = (string) ($object['status'] ?? '');
            $mappedStatus = match ($providerStatus) {
                'active', 'trialing' => $providerStatus,
                'past_due', 'unpaid', 'incomplete', 'incomplete_expired', 'canceled', 'paused' => $providerStatus,
                default => 'past_due',
            };
            $periodEnd = isset($object['current_period_end'])
                ? gmdate('Y-m-d H:i:s', (int) $object['current_period_end'])
                : null;
            $cancelAtPeriodEnd = !empty($object['cancel_at_period_end']) ? 1 : 0;
            $database->prepare(
                'UPDATE subscriptions SET status = ?, current_period_end = ?, cancel_at_period_end = ?, updated_at = ?
                 WHERE provider_subscription_id = ?'
            )->execute([$mappedStatus, $periodEnd, $cancelAtPeriodEnd, $now, $providerId]);
            $metadata = $object['metadata'] ?? [];
            if (is_object($metadata)) {
                $metadata = $metadata->toArray();
            }
            if (is_array($metadata) && ($metadata['purchase_type'] ?? '') === 'plan' && !empty($metadata['plan_key'])) {
                $planLookup = $database->prepare('SELECT id, plan_key FROM plans WHERE plan_key = ? AND active = 1');
                $planLookup->execute([(string) $metadata['plan_key']]);
                $plan = $planLookup->fetch();
                if ($plan && $plan['plan_key'] !== 'free_trial') {
                    $database->prepare(
                        'UPDATE subscriptions SET plan_id = ? WHERE provider_subscription_id = ?'
                    )->execute([(int) $plan['id'], $providerId]);
                    $database->prepare(
                        'UPDATE workspaces SET plan = ?, updated_at = ?
                         WHERE id = (SELECT workspace_id FROM subscriptions WHERE provider_subscription_id = ?)'
                    )->execute([(string) $plan['plan_key'], $now, $providerId]);
                }
            }
            $database->prepare(
                'UPDATE application_subscriptions SET status = ?, current_period_end = ?, cancel_at_period_end = ?, updated_at = ?
                 WHERE stripe_subscription_id = ?'
            )->execute([$mappedStatus, $periodEnd, $cancelAtPeriodEnd, $now, $providerId]);
            if (in_array($mappedStatus, ['canceled', 'unpaid', 'incomplete_expired'], true)) {
                $database->prepare(
                    'DELETE FROM application_installations
                     WHERE workspace_id = (SELECT workspace_id FROM application_subscriptions WHERE stripe_subscription_id = ?)
                       AND application_id = (SELECT application_id FROM application_subscriptions WHERE stripe_subscription_id = ?)'
                )->execute([$providerId, $providerId]);
                $database->prepare(
                    'UPDATE workspace_storage_addons SET active = 0
                     WHERE subscription_item_id IN (
                       SELECT si.id FROM subscription_items si JOIN subscriptions s ON s.id = si.subscription_id
                       WHERE s.provider_subscription_id = ?
                     )'
                )->execute([$providerId]);
                $database->prepare(
                    "UPDATE workspaces SET plan = 'free_trial'
                     WHERE id = (
                       SELECT workspace_id FROM subscriptions WHERE provider_subscription_id = ?
                     ) AND NOT EXISTS (
                       SELECT 1 FROM subscriptions s JOIN plans p ON p.id = s.plan_id
                       WHERE s.workspace_id = workspaces.id AND s.status IN ('active', 'trialing')
                         AND p.plan_key <> 'free_trial'
                     )"
                )->execute([$providerId]);
            }
        } elseif ($eventType === 'invoice.paid' || $eventType === 'invoice.payment_succeeded' || $eventType === 'invoice.payment_failed') {
            $providerSubscriptionId = $object['subscription'] ?? '';
            if (is_array($providerSubscriptionId)) {
                $providerSubscriptionId = $providerSubscriptionId['id'] ?? '';
            }
            $lookup = $database->prepare(
                'SELECT id, workspace_id FROM subscriptions WHERE provider_subscription_id = ?
                 UNION SELECT NULL AS id, workspace_id FROM application_subscriptions WHERE stripe_subscription_id = ? LIMIT 1'
            );
            $lookup->execute([(string) $providerSubscriptionId, (string) $providerSubscriptionId]);
            $subscription = $lookup->fetch();
            if ($subscription) {
                $paymentStatus = $eventType === 'invoice.payment_failed' ? 'failed' : 'succeeded';
                $paymentIntent = $object['payment_intent'] ?? '';
                if (is_array($paymentIntent)) {
                    $paymentIntent = $paymentIntent['id'] ?? '';
                }
                $paymentId = (string) ($object['id'] ?? $paymentIntent);
                $metadata = [];
                if (!empty($object['hosted_invoice_url'])) {
                    $metadata['receipt_url'] = (string) $object['hosted_invoice_url'];
                }
                bizcore_billing_write_payment(
                    (int) $subscription['workspace_id'],
                    $subscription['id'] === null ? null : (int) $subscription['id'],
                    $paymentId,
                    (int) ($object['amount_paid'] ?? $object['amount_due'] ?? 0),
                    (string) ($object['currency'] ?? 'usd'),
                    $paymentStatus,
                    $metadata
                );
                if ($eventType === 'invoice.payment_failed') {
                    $hosts = $database->prepare(
                        'SELECT user_id FROM workspace_members WHERE workspace_id = ? AND role = "host" AND joined_at IS NOT NULL'
                    );
                    $hosts->execute([(int) $subscription['workspace_id']]);
                    foreach ($hosts->fetchAll(PDO::FETCH_COLUMN) as $hostId) {
                        bizcore_create_notification(
                            (int) $hostId,
                            'billing',
                            'Payment failed',
                            'Stripe could not collect your subscription payment. Update your payment method to avoid interruption.',
                            'index.php?view=billing'
                        );
                    }
                }
            }
        } elseif ($eventType === 'checkout.session.expired' || $eventType === 'checkout.session.async_payment_failed') {
            $metadata = $object['metadata'] ?? [];
            $requestId = (int) ($metadata['request_id'] ?? 0);
            if ($requestId > 0) {
                $database->prepare(
                    'UPDATE application_requests SET status = "pending", checkout_session_id = NULL, updated_at = ?
                     WHERE id = ? AND status = "checkout_pending"'
                )->execute([$now, $requestId]);
            }
        }

        $database->prepare(
            'UPDATE stripe_webhook_events SET processing_status = "processed", processed_at = ?, error_message = NULL WHERE event_id = ?'
        )->execute([$now, $eventId]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        $upsert = $database->prepare(
            $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'INSERT INTO stripe_webhook_events (event_id, event_type, processing_status, error_message, received_at)
                   VALUES (?, ?, "failed", ?, ?) ON DUPLICATE KEY UPDATE processing_status = "failed", error_message = VALUES(error_message)'
                : 'INSERT INTO stripe_webhook_events (event_id, event_type, processing_status, error_message, received_at)
                   VALUES (?, ?, "failed", ?, ?) ON CONFLICT(event_id) DO UPDATE SET processing_status = "failed", error_message = excluded.error_message'
        );
        $upsert->execute([$eventId, $eventType, mb_substr($exception->getMessage(), 0, 2000), $now]);
        throw $exception;
    }
}

function bizcore_billing_process_expired_trials(): int
{
    $database = bizcore_database();
    $statement = $database->query(
        "SELECT w.id, w.owner_user_id, w.name FROM workspaces w
         WHERE w.plan = 'free_trial' AND w.trial_ends_at IS NOT NULL AND w.trial_ends_at < '" . gmdate('Y-m-d H:i:s') . "'
           AND NOT EXISTS (
             SELECT 1 FROM billing_trial_notices n WHERE n.workspace_id = w.id
           )
           AND NOT EXISTS (
             SELECT 1 FROM subscriptions s JOIN plans p ON p.id = s.plan_id
             WHERE s.workspace_id = w.id AND s.status IN ('active', 'trialing') AND p.plan_key <> 'free_trial'
           )"
    );
    $expired = $statement->fetchAll();
    $insert = $database->prepare('INSERT INTO billing_trial_notices (workspace_id, notified_at) VALUES (?, ?)');
    foreach ($expired as $workspace) {
        $insert->execute([(int) $workspace['id'], gmdate('Y-m-d H:i:s')]);
        bizcore_create_notification(
            (int) $workspace['owner_user_id'],
            'billing',
            'Your Free Trial has ended',
            'Your data remains available. Upgrade your membership to invite team members, buy paid apps, or add paid allowances.',
            'index.php?view=billing'
        );
    }
    return count($expired);
}
