<?php
declare(strict_types=1);

// Explicit, local fixture setup. The shared bootstrap enforces the _test suffix.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap-database.php';
$pdo = db();
require __DIR__ . '/../tools/import-dictionaries-to-db.php';

$email = 'fixture.resident@example.invalid';
$find = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$find->execute([$email]);
$resident = (int) $find->fetchColumn();
if ($resident === 0) {
    $pdo->prepare("INSERT INTO users(full_name,email,password_hash,role,status,email_verified,address,zone) VALUES(?,?,?,'resident','verified',1,?,?)")
        ->execute(['Fixture Resident', $email, password_hash('TestFixtureOnly@2026', PASSWORD_BCRYPT), 'Synthetic test address', 'Fixture Purok']);
    $resident = (int) $pdo->lastInsertId();
}
$find = $pdo->prepare('SELECT id FROM document_requests WHERE reference_no = ?');
$find->execute(['BG-TEST-FIXTURE-001']);
if (!$find->fetchColumn()) {
    $pdo->prepare("INSERT INTO document_requests(user_id,reference_no,document_type,purpose,status) VALUES(?,?,'indigency','Automated test fixture','pending')")
        ->execute([$resident,'BG-TEST-FIXTURE-001']);
}
echo "Prepared local fixture database: " . $_ENV['DB_NAME'] . "\n";
