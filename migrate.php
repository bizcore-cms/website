<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/database.php';

try {
    $database = bizcore_database();
    echo 'BIZCORE database connected and migrations applied successfully.' . PHP_EOL;
    echo 'Database driver: ' . $database->getAttribute(PDO::ATTR_DRIVER_NAME) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Database setup failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
