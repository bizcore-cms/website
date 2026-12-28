<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/billing.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Stripe webhooks require POST.']);
    exit;
}

$config = bizcore_billing_config();
if ($config['webhook_secret'] === '' || !class_exists(\Stripe\Webhook::class)) {
    http_response_code(503);
    echo json_encode(['error' => 'Stripe webhook verification is not configured.']);
    exit;
}

$payload = file_get_contents('php://input');
$signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
if (!is_string($payload) || $payload === '' || $signature === '') {
    http_response_code(400);
    echo json_encode(['error' => 'A signed Stripe webhook payload is required.']);
    exit;
}

try {
    $eventData = bizcore_billing_verify_webhook($payload, $signature);
} catch (InvalidArgumentException $exception) {
    error_log('BIZCORE rejected a Stripe webhook signature or payload: ' . $exception->getMessage());
    http_response_code(400);
    echo json_encode(['error' => 'Invalid Stripe webhook signature or payload.']);
    exit;
}

try {
    if (in_array($eventData['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
        $session = $eventData['data']['object'] ?? [];
        $providerSubscriptionId = $session['subscription'] ?? '';
        if (is_string($providerSubscriptionId) && $providerSubscriptionId !== '') {
            $subscription = bizcore_billing_stripe_client()->subscriptions->retrieve($providerSubscriptionId, []);
            $eventData['data']['object']['current_period_end'] = (int) $subscription->current_period_end;
            $eventData['data']['object']['subscription_status'] = (string) $subscription->status;
        }
    }
    bizcore_billing_handle_stripe_event($eventData);
    http_response_code(200);
    echo json_encode(['received' => true]);
} catch (Throwable $exception) {
    error_log('BIZCORE Stripe webhook processing failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Stripe webhook processing failed.']);
}
