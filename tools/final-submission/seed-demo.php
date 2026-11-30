<?php
declare(strict_types=1);

// CLI only. This creates synthetic content in a NEW, explicitly named local demo DB.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$options = getopt('', ['database:', 'port:', 'url:']);
$database = $options['database'] ?? '';
$port = (int)($options['port'] ?? 3306);
$url = $options['url'] ?? 'http://localhost/BarangGabay';
require __DIR__ . '/demo-config.php';
submission_demo_environment($database, $port, $url);
$connection = new PDO('mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$check = $connection->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
$check->execute([$database]);
if ((int)$check->fetchColumn() > 0) {
    fwrite(STDERR, "Refusing to seed a database that already contains tables. Choose a new name ending in _submission_demo.\n");
    exit(1);
}
require dirname(__DIR__, 2) . '/app/bootstrap.php';
$pdo = db();
require dirname(__DIR__, 2) . '/tools/import-dictionaries-to-db.php';
$password = 'DemoOnly@2026';
$hash = password_hash($password, PASSWORD_BCRYPT);
$pdo->prepare("UPDATE users SET full_name = 'Demo System Administrator', email = 'system@example.invalid', password_hash = ?, locale = 'fil' WHERE role = 'superadmin'")->execute([$hash]);
$insertUser = $pdo->prepare('INSERT INTO users (full_name,email,password_hash,role,status,email_verified,address,zone,locale) VALUES (?,?,?,?,?,1,?,?,?)');
$users = [
    ['Demo Barangay Administrator', 'admin@example.invalid', 'admin', 'verified'],
    ['Demo Barangay Staff', 'staff@example.invalid', 'staff', 'verified'],
    ['Demo Resident', 'resident@example.invalid', 'resident', 'verified'],
    ['Demo Resident Two', 'resident2@example.invalid', 'resident', 'verified'],
    ['Demo Pending Resident', 'pending@example.invalid', 'resident', 'pending'],
];
$ids = [];
foreach ($users as [$name,$email,$role,$status]) {
    $insertUser->execute([$name,$email,$hash,$role,$status,'Sample address - academic demonstration only','Demo Purok','fil']);
    $ids[$role === 'resident' && $status === 'pending' ? 'pending' : $email] = (int)$pdo->lastInsertId();
}
$admin = $ids['admin@example.invalid'];
$resident = $ids['resident@example.invalid'];
foreach ([
    'hazard_auto_enabled' => '0', 'hazard_auto_sms' => '0',
    'gcash_receive_name' => 'Demo account - payments disabled', 'gcash_receive_number' => '', 'gcash_receive_qr' => '',
    'gcash_qr_mary_jane_p_v1' => '1',
    'paymongo_checkout_enabled' => false, 'sms_enabled' => false,
    'hazard_advisory_text' => '', 'hazard_advisory_fil' => '',
    'system_tagline' => 'Connecting Residents. Simplifying Governance.',
] as $key => $value) App\Models\Setting::set($key, $value, $admin);
$ann = $pdo->prepare("INSERT INTO announcements(title,slug,body,category,urgency,author_id,status,published_at,is_sample) VALUES(?,?,?,?,?,?,'published',NOW(),1)");
$announcements = [
    ['Demo: Libreng Health Check-up', 'demo-health-checkup', '<p>Halimbawang anunsyo para sa demonstrasyon ng sistema.</p><p>Inaanyayahan ang mga residente sa libreng blood pressure screening at konsultasyon sa Barangay Hall, Disyembre 2, 2026, 8:00 AM hanggang 12:00 NN.</p><p>Magdala ng sariling tubig at listahan ng kasalukuyang gamot. Hindi ito tunay na iskedyul ng barangay.</p>', 'health', 'important'],
    ['Demo: Coastal Clean-up Drive', 'demo-coastal-cleanup', '<p>Halimbawang anunsyo lamang. Sama-sama nating pangalagaan ang kalinisan ng ating baybayin.</p><p>Ang demonstration clean-up drive ay nakatakda sa Disyembre 5, 2026. Magdala ng guwantes, sumbrero, at sariling tubig.</p>', 'social', 'normal'],
    ['Demo: Iskedyul ng Barangay Services', 'demo-office-schedule', '<p>Halimbawang impormasyon para sa final project.</p><p>Makikita sa portal ang mga anunsyo, programa, ordinansa, at mga serbisyo. Gumamit ng verified resident account upang magsumite at subaybayan ang document request.</p>', 'government', 'normal'],
];
foreach ($announcements as $a) $ann->execute([...$a, $admin]);
$event = $pdo->prepare("INSERT INTO events(title,slug,description,venue,event_date,end_date,created_by,status,is_sample) VALUES(?,?,?,?,?,?,?,'upcoming',1)");
$event->execute(['Demo: Community Health Day','demo-community-health-day','Halimbawang programa para sa academic demonstration. Libreng health screening, nutrition discussion, at community consultation. Hindi ito tunay na iskedyul.','Barangay Hall (demo venue)','2026-12-02 08:00:00','2026-12-02 12:00:00',$admin]);
$event->execute(['Demo: Coastal Clean-up','demo-coastal-cleanup-event','Halimbawang volunteer activity para ipakita ang event calendar at registration features.','Bayogo Coastal Area (demo venue)','2026-12-05 07:00:00','2026-12-05 10:00:00',$admin]);
$pdfDir = dirname(__DIR__,2) . '/public/uploads/final-submission-demo';
if (!is_dir($pdfDir)) mkdir($pdfDir,0775,true);
$pdf = new Fpdf\Fpdf(); $pdf->AddPage(); $pdf->SetFont('Arial','B',16);
$pdf->MultiCell(0,9,'DEMONSTRATION DOCUMENT - NOT AN OFFICIAL ORDINANCE');
$pdf->Ln(8); $pdf->SetFont('Arial','B',13); $pdf->MultiCell(0,8,'Sample Waste Segregation Policy');
$pdf->SetFont('Arial','',11); $pdf->MultiCell(0,7,"Reference: DEMO-2026-001\n\nThis synthetic document is created only to demonstrate the BarangGabay ordinance repository. It has no legal effect.\n\n1. Separate biodegradable, recyclable, and residual waste.\n2. Keep shared spaces clean.\n3. Contact the barangay office for real collection schedules and current rules.\n\nAny displayed summary is a demonstration and must not be treated as legal advice or an official barangay instruction.");
$pdf->Output('F',$pdfDir . '/sample-ordinance.pdf');
$pdo->prepare("INSERT INTO ordinances(title,ordinance_no,description,category,file_url,enacted_date,uploaded_by,status,is_sample) VALUES(?,?,?,?,?,?,?,'active',1)")
    ->execute(['Demo: Waste Segregation Policy','DEMO-2026-001','Synthetic sample document for the academic demonstration; not an official ordinance.','Environment',rtrim($url,'/') . '/uploads/final-submission-demo/sample-ordinance.pdf','2026-11-01',$admin]);
$pdo->prepare("INSERT INTO notifications(user_id,title,message,type) VALUES(?,?,?,'system')")
    ->execute([$resident,'Maligayang pagdating sa BarangGabay','Demo account: maaari mong tingnan ang mga anunsyo, programa, at ordinansa.']);
echo "Created isolated synthetic demo: {$database} at 127.0.0.1:{$port}\n";
echo "Accounts: resident@example.invalid, staff@example.invalid, admin@example.invalid, system@example.invalid\n";
echo "Demo-only password for all accounts: {$password}\n";
echo "No existing database was changed; external provider credentials are disabled.\n";
