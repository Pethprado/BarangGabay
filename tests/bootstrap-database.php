<?php
declare(strict_types=1);

// This suite writes fixtures. Only a local, explicitly disposable database
// with a _test suffix is allowed; never load the application's .env file.
$name = getenv('BG_TEST_DB_NAME') ?: 'baranggabay_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/D', $name)) {
    throw new RuntimeException('BG_TEST_DB_NAME must end in _test.');
}

define('BARANGGABAY_DATABASE_TESTS', true);
$_ENV['APP_ENV'] = 'testing';
$_ENV['APP_URL'] = 'http://localhost';
$_ENV['DATABASE_URL'] = '';
$_ENV['MYSQL_URL'] = '';
$_ENV['DB_HOST'] = '127.0.0.1';
$_ENV['DB_PORT'] = getenv('BG_TEST_DB_PORT') ?: '3306';
$_ENV['DB_NAME'] = $name;
$_ENV['DB_USER'] = getenv('BG_TEST_DB_USER') ?: 'root';
$_ENV['DB_PASS'] = getenv('BG_TEST_DB_PASS') ?: '';
// No application .env or real outbound-service credentials belong in fixtures.
foreach (['ANTHROPIC_API_KEY', 'GEMINI_API_KEY', 'GROQ_API_KEY', 'MYMEMORY_EMAIL',
    'MOCEAN_API_TOKEN', 'MOCEAN_API_KEY', 'MOCEAN_API_SECRET',
    'ONEWAYSMS_USERNAME', 'ONEWAYSMS_PASSWORD', 'MAIL_USERNAME', 'MAIL_PASSWORD',
    'PAYMONGO_SECRET_KEY', 'PAYMONGO_PUBLIC_KEY', 'PAYMONGO_WEBHOOK_SECRET'] as $key) {
    $_ENV[$key] = '';
}
$_ENV['MAIL_HOST'] = '127.0.0.1';
$_ENV['MAIL_FROM_ADDRESS'] = 'fixture@example.invalid';
date_default_timezone_set('Asia/Manila');

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../config/database.php';

