<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$expectedToken = defined('SETUP_TOKEN') ? SETUP_TOKEN : null;
$providedToken = trim($_GET['token'] ?? ($_POST['token'] ?? ''));

if (!$expectedToken || $providedToken !== $expectedToken) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error'   => 'Forbidden. Provide the correct ?token= to run setup. Set SETUP_TOKEN in api/config/.env.php.'
    ]);
    exit;
}

function seedDatabase(PDO $pdo): void
{
    require_once __DIR__ . '/helpers.php';

    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($userCount === 0) {
        $pwCol = resolveUserPasswordColumn($pdo);
        $stmt = $pdo->prepare(
            "INSERT INTO users (full_name, username, email, role, {$pwCol}, status) VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute(['System Administrator', 'admin', 'admin@tshs.edu.ph', 'admin', password_hash('Admin@2026!', PASSWORD_DEFAULT), 'active']);
    }

    logAudit($pdo, 'system', null, 'Database seeded with admin user', 'system', null);
}

try {
    $port = defined('DB_PORT') && DB_PORT !== '' ? ';port=' . DB_PORT : '';
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . $port . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $schemaPath = __DIR__ . '/database/schema.sql';
    if (!file_exists($schemaPath)) {
        throw new RuntimeException('Schema file not found.');
    }

    $sql = file_get_contents($schemaPath);
    $statements = array_filter(array_map('trim', explode(';', $sql)));

    foreach ($statements as $statement) {
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }

    $db = getConnection();
    try { $db->exec("ALTER TABLE announcements ADD COLUMN priority VARCHAR(50) NOT NULL DEFAULT 'General Notice'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE announcements ADD COLUMN audience VARCHAR(100) NOT NULL DEFAULT 'Everyone'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE announcements ADD COLUMN created_by VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE announcements ADD COLUMN status ENUM('Published', 'Draft', 'Archived') DEFAULT 'Published'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN user_id INT NULL AFTER id"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD INDEX idx_user_id (user_id)"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN section VARCHAR(50) NULL DEFAULT 'A'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN school_year VARCHAR(50) NULL DEFAULT '2026-2027'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN dob VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN gender VARCHAR(20) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN address TEXT NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN guardian VARCHAR(255) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN guardian_contact VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_profiles ADD COLUMN photo LONGTEXT NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_roster_imports ADD COLUMN track VARCHAR(100) NULL DEFAULT 'TVL-ICT'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_roster_imports ADD COLUMN section VARCHAR(50) NULL DEFAULT 'A'"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_roster_imports ADD COLUMN company_assignment VARCHAR(255) NULL"); } catch (Throwable $e) {}
    try { $db->exec("ALTER TABLE student_roster_imports ADD COLUMN contact_number VARCHAR(50) NULL"); } catch (Throwable $e) {}

    seedDatabase($db);

    $uploadsDir = __DIR__ . '/uploads';
    if (!is_dir($uploadsDir)) {
        mkdir($uploadsDir, 0755, true);
    }

    echo json_encode([
        'success'  => true,
        'message'  => 'Database, seed data, and uploads folder are ready.',
        'database' => DB_NAME,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
    ]);
}