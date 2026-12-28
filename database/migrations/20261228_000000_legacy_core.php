<?php

declare(strict_types=1);

return static function (PDO $database): void {
    bizcore_initialize_database($database);
};
