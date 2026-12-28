<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found.');
}

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/storage.php';

if (!bizcore_r2_is_configured()) {
    fwrite(STDERR, "Cloudflare R2 is not configured; expired upload objects cannot be cleaned.\n");
    exit(1);
}

$removed = bizcore_storage_cleanup_expired_uploads(200);
fwrite(STDOUT, 'Expired R2 upload reservations cleaned: ' . $removed . PHP_EOL);
