<?php
declare(strict_types=1);

/** Configure an isolated, loopback-only demonstration with no provider credentials. */
function submission_demo_environment(string $database, int $port, string $url): void
{
    if (!preg_match('/\A[a-z0-9_]+_submission_demo\z/', $database)
        || $port < 1024 || $port > 65535
        || !in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
        throw new RuntimeException('Demo requires a local URL, a valid port, and a database ending in _submission_demo.');
    }
    $root = dirname(__DIR__, 2);
    // Predefine every local setting before immutable Dotenv is loaded. Never
    // print, copy, export, or reuse the values in the working installation.
    foreach (['.env.example', '.env'] as $file) {
        if (!is_file($root . '/' . $file)) continue;
        foreach (file($root . '/' . $file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $match)) {
                $_ENV[$match[1]] = '';
                $_SERVER[$match[1]] = '';
                putenv($match[1] . '=');
            }
        }
    }
    $values = [
        'APP_NAME' => 'BarangGabay', 'APP_URL' => rtrim($url, '/'),
        'APP_ENV' => 'development', 'APP_DEBUG' => 'true', 'APP_TIMEZONE' => 'Asia/Manila',
        'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$port,
        'DB_NAME' => $database, 'DB_USER' => 'root', 'DB_PASS' => '',
        'DATABASE_URL' => '', 'MYSQL_URL' => '',
        'JWT_SECRET' => 'local-submission-demo-only-never-use-in-production',
        'ANTHROPIC_API_KEY' => '', 'GEMINI_API_KEY' => '', 'GROQ_API_KEY' => '',
        'TTS_PROVIDER' => '', 'TTS_API_KEY' => '', 'MYMEMORY_EMAIL' => '',
        'MOCEAN_API_TOKEN' => '', 'MOCEAN_API_KEY' => '', 'MOCEAN_API_SECRET' => '',
        'MOCEAN_TEST_MODE' => 'true', 'ONEWAYSMS_TEST_MODE' => 'true',
        'ONEWAYSMS_USERNAME' => '', 'ONEWAYSMS_PASSWORD' => '',
        'ONEWAYSMS_API_USERNAME' => '', 'ONEWAYSMS_API_PASSWORD' => '',
        'ONEWAYSMS_API_KEY' => '', 'SMS_USERNAME' => '', 'SMS_PASSWORD' => '',
        'MAIL_HOST' => '127.0.0.1', 'MAIL_USERNAME' => '', 'MAIL_PASSWORD' => '',
        'MAIL_FROM_ADDRESS' => 'demo@example.invalid', 'MAIL_TIMEOUT' => '3',
        'GOOGLE_CLIENT_ID' => '', 'GOOGLE_CLIENT_SECRET' => '',
        'FACEBOOK_APP_ID' => '', 'FACEBOOK_APP_SECRET' => '', 'GOOGLE_MAPS_API_KEY' => '',
        'PAYMONGO_SECRET_KEY' => '', 'PAYMONGO_PUBLIC_KEY' => '', 'PAYMONGO_WEBHOOK_SECRET' => '',
    ];
    foreach ($values as $key => $value) {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }
}
