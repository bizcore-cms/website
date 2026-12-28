<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/billing.php';

$notified = bizcore_billing_process_expired_trials();
fwrite(STDOUT, 'Notified ' . $notified . ' expired trial workspace(s).' . PHP_EOL);
