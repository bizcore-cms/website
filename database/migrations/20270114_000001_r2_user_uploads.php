<?php

declare(strict_types=1);

return static function (PDO $database): void {
    $mysql = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $addColumn = static function (string $table, string $column, string $definition) use ($database, $mysql): void {
        if ($mysql) {
            $columns = $database->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
            $exists = in_array($column, $columns, true);
        } else {
            $columns = $database->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
            $exists = in_array($column, array_column($columns, 'name'), true);
        }
        if (!$exists) {
            $database->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
        }
    };

    $addColumn('profiles', 'profile_image_storage_backend', "VARCHAR(8) NOT NULL DEFAULT 'local'");
    $addColumn('profiles', 'profile_image_size', $mysql ? 'BIGINT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
    $addColumn('event_attachments', 'storage_backend', "VARCHAR(8) NOT NULL DEFAULT 'local'");
    $addColumn('assistant_attachments', 'storage_backend', "VARCHAR(8) NOT NULL DEFAULT 'local'");
};
