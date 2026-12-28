<?php

declare(strict_types=1);

function bizcore_run_migrations(PDO $database): void
{
    $database->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(255) PRIMARY KEY,
            applied_at VARCHAR(30) NOT NULL
        )'
    );

    $migrationFiles = glob(dirname(__DIR__) . '/database/migrations/*.php');
    if ($migrationFiles === false) {
        throw new RuntimeException('Could not list database migrations.');
    }
    sort($migrationFiles, SORT_STRING);

    $appliedStatement = $database->prepare('SELECT version FROM schema_migrations WHERE version = ?');
    $recordStatement = $database->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');

    foreach ($migrationFiles as $migrationFile) {
        $version = basename($migrationFile, '.php');
        $appliedStatement->execute([$version]);
        if ($appliedStatement->fetchColumn() !== false) {
            continue;
        }

        $migration = require $migrationFile;
        if (!is_callable($migration)) {
            throw new RuntimeException('Database migration must return a callable: ' . $version);
        }
        $migration($database);
        $recordStatement->execute([$version, gmdate('Y-m-d H:i:s')]);
    }
}
