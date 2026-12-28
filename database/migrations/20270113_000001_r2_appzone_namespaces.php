<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $mysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $columns = $database->query('SHOW COLUMNS FROM `applications`')->fetchAll(PDO::FETCH_COLUMN);
        $hasPrefix = in_array('r2_prefix', $columns, true);
    } else {
        $columns = $database->query('PRAGMA table_info("applications")')->fetchAll(PDO::FETCH_ASSOC);
        $hasPrefix = in_array('r2_prefix', array_column($columns, 'name'), true);
    }
    if (!$hasPrefix) {
        $database->exec('ALTER TABLE applications ADD COLUMN r2_prefix VARCHAR(255) NULL');
    }

    $applications = $database->query('SELECT app_key, mandatory FROM applications')->fetchAll(PDO::FETCH_ASSOC);
    $update = $database->prepare('UPDATE applications SET r2_prefix = ? WHERE app_key = ?');
    foreach ($applications as $application) {
        $appKey = (string) $application['app_key'];
        $prefix = empty($application['mandatory']) && preg_match('/^[a-z0-9_-]{1,50}$/', $appKey)
            ? 'apps/' . $appKey . '/'
            : null;
        $update->execute([$prefix, $appKey]);
    }
};
