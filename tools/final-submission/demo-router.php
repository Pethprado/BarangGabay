<?php
declare(strict_types=1);

// php -S 127.0.0.1:8080 -t public tools/final-submission/demo-router.php
// Configure optional BG_DEMO_DB/BG_DEMO_PORT before launching PHP.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$database = getenv('BG_DEMO_DB') ?: 'baranggabay_submission_demo';
$port = (int)(getenv('BG_DEMO_PORT') ?: 3306);
$url = 'http://127.0.0.1:' . (int)($_SERVER['SERVER_PORT'] ?? 8080);
$root = dirname(__DIR__,2);
require __DIR__ . '/demo-config.php';
submission_demo_environment($database,$port,$url);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$asset = realpath($root . '/public' . $path);
if ($asset && str_starts_with($asset,realpath($root . '/public') . DIRECTORY_SEPARATOR)
    && is_file($asset) && strtolower(pathinfo($asset,PATHINFO_EXTENSION)) !== 'php') return false;
require $root . '/public/index.php';
