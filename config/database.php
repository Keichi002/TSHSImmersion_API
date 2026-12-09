<?php

date_default_timezone_set('Asia/Manila');

// Load environment secrets (.env.php — NOT committed to version control)
$_envFile = __DIR__ . '/.env.php';
if (file_exists($_envFile)) {
    require_once $_envFile;
}

// Database connection constants (override in .env.php or environment variables)
function _envOrDefault(array $keys, string $default = ''): string
{
    foreach ($keys as $k) {
        $v = getenv($k);
        if ($v !== false && $v !== '') {
            return (string)$v;
        }
    }
    return $default;
}

if (!defined('DB_HOST')) define('DB_HOST', _envOrDefault(['DB_HOST', 'MYSQLHOST'], 'localhost'));
if (!defined('DB_PORT')) define('DB_PORT', _envOrDefault(['DB_PORT', 'MYSQLPORT'], '3306'));
if (!defined('DB_NAME')) define('DB_NAME', _envOrDefault(['DB_NAME', 'MYSQLDATABASE'], 'tshs_portal'));
if (!defined('DB_USER')) define('DB_USER', _envOrDefault(['DB_USER', 'MYSQLUSER'], 'root'));
if (!defined('DB_PASS')) define('DB_PASS', _envOrDefault(['DB_PASS', 'MYSQLPASSWORD'], ''));

if (!defined('SETUP_TOKEN')) {
    $envSetupToken = _envOrDefault(['SETUP_TOKEN'], '');
    if ($envSetupToken !== '') define('SETUP_TOKEN', $envSetupToken);
}
if (!defined('PORTAL_URL')) {
    $envPortalUrl = _envOrDefault(['PORTAL_URL'], '');
    if ($envPortalUrl !== '') define('PORTAL_URL', $envPortalUrl);
}

// CORS origin — falls back to production frontend domain if .env.php / env not set
if (!defined('CORS_ORIGIN')) {
    define('CORS_ORIGIN', _envOrDefault(['CORS_ORIGIN'], 'https://tshsimmersion.site,https://www.tshsimmersion.site'));
}

function apiBaseDir(): string
{
    $base = dirname(__DIR__);
    return realpath($base) ?: $base;
}

function resolveStoredUploadPath(string $rawPath): ?string
{
    $rawPath = trim($rawPath);
    if ($rawPath === '') {
        return null;
    }
    if (file_exists($rawPath) && is_file($rawPath)) {
        return $rawPath;
    }
    $baseDir = apiBaseDir();
    if (preg_match('#(?:^|[\\\\/])(uploads[\\\\/].+)$#i', $rawPath, $m)) {
        $rel = str_replace('\\', '/', $m[1]);
        $cand = $baseDir . '/' . $rel;
        if (file_exists($cand) && is_file($cand)) {
            return $cand;
        }
    }
    $cand2 = $baseDir . '/' . ltrim(str_replace('\\', '/', $rawPath), '/');
    if (file_exists($cand2) && is_file($cand2)) {
        return $cand2;
    }
    return null;
}

function ensureSchemaColumns(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    try {
        $tables = [
            "CREATE TABLE IF NOT EXISTS `announcement_recipients` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `announcement_id` INT NOT NULL,
                `user_id` INT NULL,
                `username` VARCHAR(50) NOT NULL,
                `role` VARCHAR(50) NOT NULL,
                `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                `read_at` TIMESTAMP NULL DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_ar_user` (`username`),
                INDEX `idx_ar_ann` (`announcement_id`),
                INDEX `idx_ar_unread` (`username`, `is_read`),
                UNIQUE KEY `uk_ann_user` (`announcement_id`, `username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `absence_reasons` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `student_id` INT NOT NULL,
                `username` VARCHAR(50) NOT NULL,
                `absence_date` DATE NOT NULL,
                `reason` TEXT NOT NULL,
                `dtr_record_id` INT DEFAULT NULL,
                `status` ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending',
                `reviewed_by` VARCHAR(50) DEFAULT NULL,
                `teacher_remarks` TEXT DEFAULT NULL,
                `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
                `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_ar_student` (`student_id`),
                INDEX `idx_ar_date` (`absence_date`),
                INDEX `idx_ar_status` (`status`),
                UNIQUE KEY `uk_ar` (`student_id`, `absence_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `late_time_in_reasons` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `student_id` int(11) NOT NULL,
                `username` varchar(50) NOT NULL,
                `shift_date` date NOT NULL,
                `minutes_late` int(11) NOT NULL,
                `reason` text NOT NULL,
                `status` ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending',
                `reviewed_by` VARCHAR(50) DEFAULT NULL,
                `teacher_remarks` TEXT DEFAULT NULL,
                `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_student_date` (`student_id`, `shift_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `portfolio_clearances` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `student_id` INT NOT NULL,
                `student_name` VARCHAR(255) NOT NULL,
                `username` VARCHAR(50) NOT NULL,
                `cleared_by` VARCHAR(100) NOT NULL,
                `cleared_by_id` INT NULL,
                `cleared_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `teacher_remarks` TEXT NULL,
                `requirements_summary` JSON NULL,
                `status` ENUM('cleared', 'revoked') NOT NULL DEFAULT 'cleared',
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_student_clearance` (`student_id`),
                INDEX `idx_pc_user` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `moa_submissions` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `partner_id` INT NOT NULL,
                `company_name` VARCHAR(255) NOT NULL,
                `sender_id` INT NULL,
                `sender_username` VARCHAR(100) NOT NULL,
                `sender_name` VARCHAR(255) DEFAULT NULL,
                `sender_role` VARCHAR(50) NOT NULL,
                `title` VARCHAR(255) NOT NULL,
                `notes` TEXT DEFAULT NULL,
                `file_name` VARCHAR(255) DEFAULT NULL,
                `file_type` VARCHAR(100) DEFAULT NULL,
                `file_size` INT UNSIGNED DEFAULT 0,
                `file_path` VARCHAR(500) DEFAULT NULL,
                `status` ENUM('sent','received') NOT NULL DEFAULT 'sent',
                `received_by_id` INT NULL,
                `received_by_username` VARCHAR(100) DEFAULT NULL,
                `received_by_name` VARCHAR(255) DEFAULT NULL,
                `received_at` TIMESTAMP NULL DEFAULT NULL,
                `supervisor_remarks` TEXT DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_moa_sub_partner` (`partner_id`),
                INDEX `idx_moa_sub_sender` (`sender_username`),
                INDEX `idx_moa_sub_company` (`company_name`),
                INDEX `idx_moa_sub_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($tables as $sql) {
            try { $pdo->exec($sql); } catch (Throwable $e) {}
        }

        $cols = [
            "ALTER TABLE users ADD COLUMN photo LONGTEXT NULL",
            "ALTER TABLE users ADD COLUMN track VARCHAR(100) NULL AFTER section_assignment",
            "ALTER TABLE student_profiles ADD COLUMN partner_id INT NULL AFTER company_assignment",
            "ALTER TABLE student_profiles ADD INDEX idx_partner_id (partner_id)",
            "ALTER TABLE student_profiles ADD COLUMN user_id INT NULL AFTER id",
            "ALTER TABLE student_profiles ADD INDEX idx_user_id (user_id)",
            "ALTER TABLE student_profiles ADD COLUMN section VARCHAR(50) NULL DEFAULT 'A'",
            "ALTER TABLE student_profiles ADD COLUMN school_year VARCHAR(50) NULL DEFAULT '2026-2027'",
            "ALTER TABLE student_profiles ADD COLUMN dob VARCHAR(50) NULL",
            "ALTER TABLE student_profiles ADD COLUMN gender VARCHAR(20) NULL",
            "ALTER TABLE student_profiles ADD COLUMN address TEXT NULL",
            "ALTER TABLE student_profiles ADD COLUMN guardian VARCHAR(255) NULL",
            "ALTER TABLE student_profiles ADD COLUMN guardian_contact VARCHAR(50) NULL",
            "ALTER TABLE student_profiles ADD COLUMN photo LONGTEXT NULL",
            "ALTER TABLE student_roster_imports ADD COLUMN track VARCHAR(100) NULL DEFAULT 'TVL-ICT'",
            "ALTER TABLE student_roster_imports ADD COLUMN section VARCHAR(50) NULL DEFAULT 'A'",
            "ALTER TABLE student_roster_imports ADD COLUMN company_assignment VARCHAR(255) NULL",
            "ALTER TABLE student_roster_imports ADD COLUMN contact_number VARCHAR(50) NULL",
            "ALTER TABLE announcements ADD COLUMN target_type VARCHAR(50) NOT NULL DEFAULT 'all'",
            "ALTER TABLE announcements ADD COLUMN target_value VARCHAR(255) NULL",
            "ALTER TABLE announcements ADD COLUMN author_id INT NULL",
            "ALTER TABLE announcements ADD COLUMN author_role VARCHAR(50) NOT NULL DEFAULT 'admin'",
            "ALTER TABLE announcements ADD COLUMN author_name VARCHAR(255) NULL",
            "ALTER TABLE late_time_in_reasons ADD COLUMN status ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending'",
            "ALTER TABLE late_time_in_reasons ADD COLUMN reviewed_by VARCHAR(50) DEFAULT NULL",
            "ALTER TABLE late_time_in_reasons ADD COLUMN teacher_remarks TEXT DEFAULT NULL",
            "ALTER TABLE late_time_in_reasons ADD COLUMN reviewed_at TIMESTAMP NULL DEFAULT NULL",
            "ALTER TABLE absence_reasons ADD COLUMN status ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending'",
            "ALTER TABLE absence_reasons ADD COLUMN reviewed_by VARCHAR(50) DEFAULT NULL",
            "ALTER TABLE absence_reasons ADD COLUMN teacher_remarks TEXT DEFAULT NULL",
            "ALTER TABLE absence_reasons ADD COLUMN reviewed_at TIMESTAMP NULL DEFAULT NULL",
            "ALTER TABLE student_information_sheets ADD COLUMN age INT NULL AFTER date_of_birth",
            "ALTER TABLE student_information_sheets ADD COLUMN sex VARCHAR(20) NULL AFTER place_of_birth",
            "ALTER TABLE student_information_sheets ADD COLUMN civil_status VARCHAR(50) NULL AFTER sex",
            "ALTER TABLE student_profiles ADD COLUMN age INT NULL AFTER dob",
            "ALTER TABLE student_profiles ADD COLUMN civil_status VARCHAR(50) NULL AFTER gender",
            "ALTER TABLE student_profiles ADD COLUMN place_of_birth VARCHAR(255) NULL AFTER dob",
            "ALTER TABLE accomplishment_journals MODIFY COLUMN status ENUM('pending','submitted','approved','returned') NOT NULL DEFAULT 'submitted'",
            "ALTER TABLE student_profiles ADD COLUMN placement_status VARCHAR(50) NOT NULL DEFAULT 'unassigned' AFTER partner_id",
            "ALTER TABLE partners ADD COLUMN compatible_strands TEXT NULL AFTER contact_position",
            "ALTER TABLE final_grades ADD COLUMN is_finalized TINYINT(1) NOT NULL DEFAULT 0 AFTER final_grade",
            "ALTER TABLE student_profiles ADD COLUMN supervisor_id INT NULL AFTER monitor_name",
            "ALTER TABLE student_profiles ADD COLUMN supervisor_username VARCHAR(50) NULL AFTER supervisor_id",
            "ALTER TABLE student_profiles ADD COLUMN supervisor_name VARCHAR(255) NULL AFTER supervisor_username",
            "ALTER TABLE student_assignments ADD COLUMN supervisor_id INT NULL AFTER monitor_username",
            "ALTER TABLE student_assignments ADD COLUMN supervisor_username VARCHAR(50) NULL AFTER supervisor_id",
            "ALTER TABLE student_assignments ADD COLUMN supervisor_name VARCHAR(255) NULL AFTER supervisor_username",
            "ALTER TABLE users ADD COLUMN theme_config TEXT NULL",
            "ALTER TABLE users MODIFY COLUMN company_assignment TEXT NULL",
            "ALTER TABLE users MODIFY COLUMN password_hash VARCHAR(255) NOT NULL",
            "ALTER TABLE partners ADD COLUMN moa_file_name VARCHAR(255) NULL AFTER expiration_date",
            "ALTER TABLE partners ADD COLUMN moa_file_type VARCHAR(100) NULL AFTER moa_file_name",
            "ALTER TABLE partners ADD COLUMN moa_file_size INT UNSIGNED NULL DEFAULT 0 AFTER moa_file_type",
            "ALTER TABLE partners ADD COLUMN moa_file_path VARCHAR(500) NULL AFTER moa_file_size"
        ];
        foreach ($cols as $sql) {
            try { $pdo->exec($sql); } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {}
}

function getConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $port = defined('DB_PORT') && DB_PORT !== '' ? ';port=' . DB_PORT : '';
        $dsn = 'mysql:host=' . DB_HOST . $port . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        try { $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch (Throwable $e) {}
        try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}
        ensureSchemaColumns($pdo);
    }

    return $pdo;
}

function mapFileRow(array $row): array
{
    return [
        'id'             => (int) $row['id'],
        'userId'         => $row['user_id'],
        'studentId'      => isset($row['student_id']) ? (int)$row['student_id'] : null,
        'studentName'    => $row['student_name'] ?? $row['user_id'],
        'teacherId'      => isset($row['teacher_id']) ? (int)$row['teacher_id'] : null,
        'teacherUsername'=> $row['teacher_username'] ?? null,
        'category'       => $row['category'],
        'documentName'   => $row['document_name'],
        'fileName'       => $row['file_name'],
        'fileType'       => $row['file_type'],
        'fileSize'       => (int) $row['file_size'],
        'version'        => isset($row['version']) ? (int)$row['version'] : 1,
        'status'         => $row['status'],
        'remarks'        => $row['remarks'] ?? null,
        'uploadedAt'     => $row['uploaded_at'],
        'fileUrl'        => 'api/files.php?action=download&id=' . $row['id'],
    ];
}

function mapUserRow(array $row): array
{
    $mapped = [
        'id'               => (int) $row['id'],
        'fullName'         => $row['full_name'],
        'firstName'        => $row['first_name'] ?? null,
        'middleName'       => $row['middle_name'] ?? null,
        'lastName'         => $row['last_name'] ?? null,
        'suffix'           => $row['suffix'] ?? null,
        'username'         => $row['username'],
        'email'            => $row['email'],
        'role'             => $row['role'],
        'subRole'          => $row['sub_role'] ?? null,
        'sub_role'         => $row['sub_role'] ?? null,
        'sectionAssignment'=> $row['section_assignment'] ?? null,
        'section'          => $row['section_assignment'] ?? ($row['student_section'] ?? null),
        'advisorySection'  => $row['section_assignment'] ?? null,
        'track'            => $row['track'] ?? ($row['student_track'] ?? null),
        'strand'           => $row['track'] ?? ($row['student_track'] ?? null),
        'companyAssignment'=> $row['company_assignment'] ?? null,
        'company'          => $row['company_assignment'] ?? null,
        'companyAssignments' => function_exists('parseCompanyAssignmentList')
            ? parseCompanyAssignmentList($row['company_assignment'] ?? null)
            : (!empty($row['company_assignment']) ? [$row['company_assignment']] : []),
        'status'           => $row['status'],
        'photo'            => $row['photo'] ?? ($row['face_photo'] ?? null),
        'facePhoto'        => $row['face_photo'] ?? ($row['facePhoto'] ?? null),
        'face_photo'       => $row['face_photo'] ?? ($row['facePhoto'] ?? null),
        'themeConfig'      => !empty($row['theme_config']) ? (json_decode($row['theme_config'], true) ?: null) : null,
        'createdAt'        => $row['created_at'],
        'updatedAt'        => $row['updated_at'],
        // NOTE: password_hash is intentionally never returned to the client
    ];
    if (isset($row['student_lrn'])) $mapped['lrn'] = $row['student_lrn'];
    if (isset($row['student_track'])) $mapped['track'] = $row['student_track'];
    if (isset($row['student_section'])) $mapped['section'] = $row['student_section'];
    if (isset($row['student_school_year'])) $mapped['schoolYear'] = $row['student_school_year'];
    if (isset($row['student_teacher_name'])) $mapped['teacherName'] = $row['student_teacher_name'];
    return $mapped;
}

function mapPartnerRow(array $row): array
{
    $avail = (int) ($row['slots_available'] ?? 0);
    $taken = isset($row['slots_taken']) ? (int)$row['slots_taken'] : 0;
    $remaining = isset($row['slots_remaining']) ? (int)$row['slots_remaining'] : max(0, $avail - $taken);
    $capacityPct = $avail > 0 ? min(100, (int)round(($taken / $avail) * 100)) : 0;

    $rawExpDate = trim((string) ($row['expiration_date'] ?? ''));
    $autoMoaStatus = 'active';
    if ($rawExpDate !== '') {
        $expTs = strtotime(substr($rawExpDate, 0, 10));
        $todayTs = strtotime(date('Y-m-d'));
        if ($expTs !== false && $todayTs !== false && $expTs < $todayTs) {
            $autoMoaStatus = 'expired';
        }
    }

    return [
        'id'                 => (int) $row['id'],
        'companyName'        => $row['company_name'],
        'industryType'       => $row['industry_type'] ?? '',
        'industrySector'     => $row['industry_sector'] ?? ($row['industry_type'] ?? ''),
        'companyLogo'        => $row['company_logo'] ?? '',
        'address'            => $row['address'],
        'contactPerson'      => $row['contact_person'],
        'contactPosition'    => $row['contact_position'] ?? '',
        'contactNumber'      => $row['contact_number'],
        'email'              => $row['email'],
        'slotsAvailable'     => $avail,
        'slotsTaken'         => $taken,
        'slotsRemaining'     => $remaining,
        'capacityPercentage' => $capacityPct,
        'isFull'             => $avail > 0 && $remaining <= 0,
        'compatibleStrands'  => $row['compatible_strands'] ?? '',
        'moaStatus'          => $autoMoaStatus,
        'dateSigned'         => $row['date_signed'],
        'expirationDate'     => $row['expiration_date'],
        'moaFileName'        => $row['moa_file_name'] ?? null,
        'moaFileType'        => $row['moa_file_type'] ?? null,
        'moaFileSize'        => isset($row['moa_file_size']) ? (int) $row['moa_file_size'] : 0,
        'moaFileUrl'         => !empty($row['moa_file_path']) ? ('api/moa.php?action=download&partner_id=' . (int) $row['id']) : null,
        'isActive'           => (bool) $row['is_active'],
        'createdAt'          => $row['created_at'],
        'updatedAt'          => $row['updated_at'],
    ];
}

function mapTrackRow(array $row): array
{
    return [
        'id'             => (int) $row['id'],
        'name'           => $row['name'],
        'description'    => $row['description'],
        'trackHead'      => $row['track_head'],
        'availableSlots' => (int) $row['available_slots'],
        'studentCount'   => (int) $row['student_count'],
        'avgGrade'       => (float) $row['avg_grade'],
        'completionRate' => (float) $row['completion_rate'],
        'atRiskCount'    => (int) $row['at_risk_count'],
        'status'         => $row['status'],
        'createdAt'      => $row['created_at'],
        'updatedAt'      => $row['updated_at'],
    ];
}

function mapAuditRow(array $row): array
{
    return [
        'id'           => (int) $row['id'],
        'userId'       => $row['user_id'] !== null ? (int) $row['user_id'] : null,
        'username'     => $row['username'],
        'action'       => $row['action'],
        'resourceType' => $row['resource_type'],
        'resourceId'   => $row['resource_id'] !== null ? (int) $row['resource_id'] : null,
        'status'       => $row['status'],
        'ipAddress'    => $row['ip_address'],
        'details'      => $row['details'],
        'createdAt'    => $row['created_at'],
    ];
}

function mapNotificationRow(array $row): array
{
    return [
        'id'        => (int) $row['id'],
        'username'  => $row['username'],
        'role'      => $row['role'] ?? null,
        'type'      => $row['type'],
        'title'     => $row['title'],
        'message'   => $row['message'],
        'relatedId' => $row['related_id'] ?? null,
        'isRead'    => (bool) $row['is_read'],
        'createdAt' => $row['created_at'],
    ];
}

function createNotification(PDO $pdo, string $username, ?string $role, string $type, string $title, string $message, $relatedId = null): int
{
    try {
        $stmt = $pdo->prepare('
            INSERT INTO notifications (username, role, type, title, message, related_id, is_read)
            VALUES (:username, :role, :type, :title, :message, :related_id, 0)
        ');
        $stmt->execute([
            ':username'   => trim($username),
            ':role'       => $role ? trim($role) : null,
            ':type'       => trim($type),
            ':title'      => trim($title),
            ':message'    => trim($message),
            ':related_id' => $relatedId !== null ? (string)$relatedId : null,
        ]);
        return (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        return 0;
    }
}

function logActivity(PDO $pdo, string $actorUsername, ?string $actorRole, string $eventType, string $title, string $detail, $relatedId = null): int
{
    try {
        $stmt = $pdo->prepare('
            INSERT INTO activity_logs (actor_username, actor_role, event_type, title, detail, related_id)
            VALUES (:actor_username, :actor_role, :event_type, :title, :detail, :related_id)
        ');
        $stmt->execute([
            ':actor_username' => trim($actorUsername),
            ':actor_role'     => $actorRole ? trim($actorRole) : null,
            ':event_type'     => trim($eventType),
            ':title'          => trim($title),
            ':detail'         => trim($detail),
            ':related_id'     => $relatedId !== null ? (string)$relatedId : null,
        ]);
        return (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        return 0;
    }
}
