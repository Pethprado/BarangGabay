<?php
declare(strict_types=1);

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require __DIR__ . '/../vendor/autoload.php';
}

require __DIR__ . '/../app/helpers.php';

// Unit tests must never discover or modify the developer's application DB.
// Database integration tests opt in through bootstrap-database.php instead.
if (!defined('BARANGGABAY_DATABASE_TESTS') && !function_exists('db')) {
    function db(?PDO $setInstance = null): PDO
    {
        throw new RuntimeException('Database access is disabled in unit tests. Use phpunit.database.xml.dist.');
    }
}
