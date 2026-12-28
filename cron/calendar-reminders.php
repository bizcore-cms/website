<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/notifications.php';

$processed = bizcore_process_due_calendar_reminders();
fwrite(STDOUT, 'Processed ' . $processed . ' due calendar reminder(s).' . PHP_EOL);
