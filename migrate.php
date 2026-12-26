<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/database.php';

try {
    $database = bizcore_database();
    echo 'BIZCORE database connected and schema initialized successfully.' . PHP_EOL;
    echo 'Database driver: ' . $database->getAttribute(PDO::ATTR_DRIVER_NAME) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Database setup failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
