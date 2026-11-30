<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

try {
    $sessionUser = getCurrentUserSession();
    $isCli = (php_sapi_name() === 'cli');
    $isLocal = $isCli || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', 'localhost'], true);
    $isAdmin = $sessionUser && strtolower($sessionUser['role'] ?? '') === 'admin';

    if (!$isLocal && !$isAdmin) {
        jsonError('Admin authentication required to run migrations.', 403);
    }

    $pdo = getConnection();
    $results = [];

    $addColumn = function($table, $column, $definition) use ($pdo, &$results) {
        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            $results[] = "✓ Added column {$table}.{$column}";
        } catch (Throwable $e) {
            $results[] = "→ Column {$table}.{$column} already exists (skipped)";
        }
    };

    $addIndex = function($table, $indexName, $columns, $isUnique = false) use ($pdo, &$results) {
        try {
            $type = $isUnique ? 'UNIQUE KEY' : 'INDEX';
            $pdo->exec("ALTER TABLE `{$table}` ADD {$type} `{$indexName}` ({$columns})");
            $results[] = "✓ Added {$type} {$indexName} on {$table}";
        } catch (Throwable $e) {
            $results[] = "→ Index {$indexName} on {$table} already exists (skipped)";
        }
    };

    $createTable = function($sql, $tableName) use ($pdo, &$results) {
        try {
            $pdo->exec($sql);
            $results[] = "✓ Verified/created table {$tableName}";
        } catch (Throwable $e) {
            $results[] = "✗ Error with table {$tableName}: " . $e->getMessage();
        }
    };

    
    
    $addColumn('student_profiles', 'teacher_id', 'INT NULL');
    $addColumn('student_profiles', 'teacher_username', 'VARCHAR(50) NULL');
    $addColumn('student_profiles', 'teacher_name', 'VARCHAR(255) NULL');
    $addColumn('student_profiles', 'face_descriptor', 'MEDIUMTEXT NULL');
    $addColumn('student_profiles', 'face_photo', 'MEDIUMTEXT NULL');
    $addColumn('student_profiles', 'face_registered_at', 'TIMESTAMP NULL DEFAULT NULL');
    $addColumn('student_profiles', 'photo', 'LONGTEXT NULL');
    $addColumn('student_profiles', 'shift_start_time', "TIME NOT NULL DEFAULT '08:00:00'");
    $addColumn('student_profiles', 'sync_id', 'VARCHAR(100) NULL');
    $addIndex('student_profiles', 'uk_sync_id', '`sync_id`', true);
    $addColumn('student_profiles', 'offline_created', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addIndex('student_profiles', 'uk_student_email', '`email`', true);
    $addColumn('student_profiles', 'semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");
    $addColumn('student_profiles', 'strand', 'VARCHAR(100) DEFAULT NULL COMMENT "Alias of track for clarity"');
    $addColumn('student_profiles', 'monitor_id', 'INT NULL');
    $addColumn('student_profiles', 'monitor_username', 'VARCHAR(50) NULL');
    $addColumn('student_profiles', 'monitor_name', 'VARCHAR(255) NULL');
    $addColumn('student_profiles', 'job_description', 'TEXT NULL');
    $addColumn('student_profiles', 'job_title', 'VARCHAR(255) NULL');
    $addIndex('student_profiles', 'idx_teacher_id', '`teacher_id`');
    $addIndex('student_profiles', 'idx_teacher_username', '`teacher_username`');
    $addIndex('student_profiles', 'idx_monitor_id', '`monitor_id`');
    $addIndex('student_profiles', 'idx_monitor_username', '`monitor_username`');
    $addIndex('student_profiles', 'idx_semester', '`semester`');

    
    
    $addColumn('users', 'sub_role', 'VARCHAR(50) DEFAULT NULL COMMENT "monitor, adviser, head_coordinator"');
    $addColumn('users', 'section_assignment', 'VARCHAR(100) DEFAULT NULL COMMENT "Adviser assigned section"');
    $addIndex('users', 'idx_sub_role', '`sub_role`');

    
    
    $addColumn('dtr_records', 'sync_id', 'VARCHAR(100) NULL');
    $addIndex('dtr_records', 'uk_dtr_sync_id', '`sync_id`', true);
    $addColumn('dtr_records', 'offline_created', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addColumn('dtr_records', 'photo_data', 'MEDIUMTEXT NULL');
    $addColumn('dtr_records', 'am_time_in', 'TIME NULL');
    $addColumn('dtr_records', 'am_time_out', 'TIME NULL');
    $addColumn('dtr_records', 'pm_time_in', 'TIME NULL');
    $addColumn('dtr_records', 'pm_time_out', 'TIME NULL');
    $addColumn('dtr_records', 'absence_reason', 'TEXT NULL');
    $addColumn('dtr_records', 'school_year', "VARCHAR(20) NOT NULL DEFAULT '2026-2027'");
    $addColumn('dtr_records', 'semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");
    $addColumn('dtr_records', 'lat_in', 'DECIMAL(10,7) NULL');
    $addColumn('dtr_records', 'lng_in', 'DECIMAL(10,7) NULL');
    $addColumn('dtr_records', 'lat_out', 'DECIMAL(10,7) NULL');
    $addColumn('dtr_records', 'lng_out', 'DECIMAL(10,7) NULL');

    
    
    $addColumn('accomplishment_journals', 'sync_id', 'VARCHAR(100) NULL');
    $addIndex('accomplishment_journals', 'uk_journal_sync_id', '`sync_id`', true);
    $addColumn('accomplishment_journals', 'offline_created', 'TINYINT(1) NOT NULL DEFAULT 0');
    $addColumn('accomplishment_journals', 'school_year', "VARCHAR(20) NOT NULL DEFAULT '2026-2027'");
    $addColumn('accomplishment_journals', 'semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");
    $addColumn('accomplishment_journals', 'captions', 'TEXT NULL COMMENT "Photo captions JSON"');

    
    
    $addColumn('partners', 'industry_type', 'VARCHAR(100) DEFAULT NULL');
    $addColumn('partners', 'company_logo', 'VARCHAR(500) DEFAULT NULL');
    $addColumn('partners', 'industry_sector', 'VARCHAR(150) DEFAULT NULL');
    $addColumn('partners', 'contact_position', 'VARCHAR(150) DEFAULT NULL');
    $addIndex('partners', 'idx_industry_type', '`industry_type`');

    
    
    $addColumn('student_assignments', 'school_year', "VARCHAR(20) NOT NULL DEFAULT '2026-2027'");
    $addColumn('student_assignments', 'semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");
    $addColumn('student_assignments', 'job_description', 'TEXT NULL');
    $addColumn('student_assignments', 'job_title', 'VARCHAR(255) NULL');
    $addColumn('student_assignments', 'teacher_id', 'INT NULL');
    $addColumn('student_assignments', 'teacher_username', 'VARCHAR(50) NULL');
    $addColumn('student_assignments', 'monitor_id', 'INT NULL');
    $addColumn('student_assignments', 'monitor_username', 'VARCHAR(50) NULL');
    $addIndex('student_assignments', 'idx_sa_school_year', '`school_year`');

    
    
    $addColumn('academic_records', 'semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");
    $addIndex('academic_records', 'idx_ar_semester', '`semester`');

    
    
    $addColumn('system_settings', 'shift_start_time', "TIME NOT NULL DEFAULT '08:00:00'");
    $addColumn('system_settings', 'shift_end_time', "TIME NOT NULL DEFAULT '17:00:00'");
    $addColumn('system_settings', 'grace_period_minutes', 'INT NOT NULL DEFAULT 5');
    $addColumn('system_settings', 'late_threshold_minutes', 'INT NOT NULL DEFAULT 15');
    $addColumn('system_settings', 'workdays', "VARCHAR(50) NOT NULL DEFAULT 'Mon,Tue,Wed,Thu,Fri'");
    $addColumn('system_settings', 'current_semester', "VARCHAR(20) NOT NULL DEFAULT '1st Semester'");

    
    
    $addColumn('evaluations', 'school_year', "VARCHAR(20) DEFAULT '2026-2027'");
    $addColumn('evaluations', 'semester', "VARCHAR(20) DEFAULT '1st Semester'");
    $addColumn('evaluations', 'section', 'VARCHAR(50) DEFAULT NULL');

    
    
    $addColumn('files', 'school_year', "VARCHAR(20) DEFAULT '2026-2027'");
    $addColumn('files', 'semester', "VARCHAR(20) DEFAULT '1st Semester'");

    
    
    $addColumn('student_roster_imports', 'track', "VARCHAR(100) NULL DEFAULT 'TVL-ICT'");
    $addColumn('student_roster_imports', 'section', 'VARCHAR(50) NULL DEFAULT \'A\'');
    $addColumn('student_roster_imports', 'company_assignment', 'VARCHAR(255) NULL');
    $addColumn('student_roster_imports', 'contact_number', 'VARCHAR(50) NULL');
    $addColumn('student_roster_imports', 'school_year', "VARCHAR(20) DEFAULT '2026-2027'");

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `student_faces` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `username` VARCHAR(50) NOT NULL,
            `student_name` VARCHAR(255) NOT NULL,
            `face_descriptor` MEDIUMTEXT NOT NULL,
            `face_photo` MEDIUMTEXT NULL,
            `registered_by` VARCHAR(50) DEFAULT 'system',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_username` (`username`),
            INDEX `idx_student_id` (`student_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'student_faces');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `moa_signatories` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `partner_id` INT NOT NULL,
            `signatory_name` VARCHAR(255) NOT NULL,
            `position` VARCHAR(255) DEFAULT NULL,
            `tin` VARCHAR(50) DEFAULT NULL,
            `address` TEXT DEFAULT NULL,
            `gov_id_type` VARCHAR(100) DEFAULT NULL,
            `gov_id_number` VARCHAR(100) DEFAULT NULL,
            `gov_id_image` VARCHAR(500) DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_partner_id` (`partner_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'moa_signatories');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `student_teacher_assignments` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `teacher_id` INT NOT NULL,
            `assignment_type` ENUM('primary','monitor') NOT NULL DEFAULT 'primary',
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `semester` VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            `assigned_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_sta_student` (`student_id`),
            INDEX `idx_sta_teacher` (`teacher_id`),
            UNIQUE KEY `uk_sta` (`student_id`, `teacher_id`, `assignment_type`, `school_year`, `semester`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'student_teacher_assignments');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `portfolio_reflections` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `username` VARCHAR(50) NOT NULL,
            `reflection_text` TEXT NOT NULL,
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `semester` VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_pr_student` (`student_id`),
            INDEX `idx_pr_username` (`username`),
            UNIQUE KEY `uk_pr_student_sy_sem` (`student_id`, `school_year`, `semester`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'portfolio_reflections');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `supervisor_evaluations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `supervisor_id` INT NOT NULL,
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `semester` VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            `nature_of_business` INT NOT NULL DEFAULT 0,
            `products_services` INT NOT NULL DEFAULT 0,
            `target_clientele` INT NOT NULL DEFAULT 0,
            `organizational_structure` INT NOT NULL DEFAULT 0,
            `company_rules` INT NOT NULL DEFAULT 0,
            `safety_quality` INT NOT NULL DEFAULT 0,
            `dtr_compliance` INT NOT NULL DEFAULT 0,
            `daily_journal` INT NOT NULL DEFAULT 0,
            `hands_on_performance` INT NOT NULL DEFAULT 0,
            `punctuality` INT NOT NULL DEFAULT 0,
            `grooming` INT NOT NULL DEFAULT 0,
            `behavior` INT NOT NULL DEFAULT 0,
            `total_score` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `rating_60pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `endorsement` VARCHAR(255) DEFAULT NULL,
            `comments` TEXT DEFAULT NULL,
            `status` ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
            `submitted_at` TIMESTAMP NULL DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_se_student` (`student_id`),
            INDEX `idx_se_supervisor` (`supervisor_id`),
            UNIQUE KEY `uk_se` (`student_id`, `supervisor_id`, `school_year`, `semester`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'supervisor_evaluations');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `teacher_evaluations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `teacher_id` INT NOT NULL,
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `semester` VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            `curriculum_alignment` INT NOT NULL DEFAULT 0,
            `journal_completeness` INT NOT NULL DEFAULT 0,
            `requirements_compliance` INT NOT NULL DEFAULT 0,
            `portfolio_presentation` INT NOT NULL DEFAULT 0,
            `total_score` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `rating_40pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `comments` TEXT DEFAULT NULL,
            `status` ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
            `submitted_at` TIMESTAMP NULL DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_te_student` (`student_id`),
            INDEX `idx_te_teacher` (`teacher_id`),
            UNIQUE KEY `uk_te` (`student_id`, `teacher_id`, `school_year`, `semester`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'teacher_evaluations');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `final_grades` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `semester` VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            `supervisor_score` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `supervisor_weighted` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `teacher_score` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `teacher_weighted` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `final_grade` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `remarks` TEXT DEFAULT NULL,
            `computed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_fg_student` (`student_id`),
            INDEX `idx_fg_sy` (`school_year`, `semester`),
            UNIQUE KEY `uk_fg` (`student_id`, `school_year`, `semester`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'final_grades');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `student_job_descriptions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `username` VARCHAR(50) NOT NULL,
            `job_title` VARCHAR(255) DEFAULT NULL,
            `job_description` TEXT NOT NULL,
            `company_name` VARCHAR(255) DEFAULT NULL,
            `school_year` VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_jd_student` (`student_id`),
            INDEX `idx_jd_username` (`username`),
            UNIQUE KEY `uk_jd` (`student_id`, `school_year`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'student_job_descriptions');

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `absence_reasons` (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'absence_reasons');

    $addColumn('absence_reasons', 'status', "ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending'");
    $addColumn('absence_reasons', 'reviewed_by', "VARCHAR(50) DEFAULT NULL");
    $addColumn('absence_reasons', 'teacher_remarks', "TEXT DEFAULT NULL");
    $addColumn('absence_reasons', 'reviewed_at', "TIMESTAMP NULL DEFAULT NULL");

    
    
    $addColumn('late_time_in_reasons', 'status', "ENUM('pending','reviewed','excused','unexcused') NOT NULL DEFAULT 'pending'");
    $addColumn('late_time_in_reasons', 'reviewed_by', "VARCHAR(50) DEFAULT NULL");
    $addColumn('late_time_in_reasons', 'teacher_remarks', "TEXT DEFAULT NULL");
    $addColumn('late_time_in_reasons', 'reviewed_at', "TIMESTAMP NULL DEFAULT NULL");

    
    
    $createTable("
        CREATE TABLE IF NOT EXISTS `announcement_recipients` (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ", 'announcement_recipients');

    $addColumn('announcements', 'target_type', "VARCHAR(50) NOT NULL DEFAULT 'all'");
    $addColumn('announcements', 'target_value', "VARCHAR(255) NULL");
    $addColumn('announcements', 'author_id', "INT NULL");
    $addColumn('announcements', 'author_role', "VARCHAR(50) NOT NULL DEFAULT 'admin'");
    $addColumn('announcements', 'author_name', "VARCHAR(255) NULL");

    

    
    $backfill1 = $pdo->exec("
        UPDATE student_profiles sp
        INNER JOIN users u ON u.email = sp.email AND u.role = 'student'
        SET sp.user_id = u.id
        WHERE sp.user_id IS NULL AND sp.email IS NOT NULL AND sp.email != ''
    ");
    if ($backfill1) $results[] = "✓ Backfilled user_id for {$backfill1} profile(s) by email match";

    $backfill2 = $pdo->exec("
        UPDATE student_profiles SET strand = track WHERE strand IS NULL OR strand = ''
    ");
    if ($backfill2) $results[] = "✓ Backfilled strand from track for {$backfill2} profile(s)";

    $backfillFacePhoto = $pdo->exec("
        UPDATE student_profiles SET photo = face_photo WHERE (photo IS NULL OR photo = '') AND face_photo IS NOT NULL AND face_photo != ''
    ");
    if ($backfillFacePhoto) $results[] = "✓ Backfilled photo from face_photo for {$backfillFacePhoto} profile(s)";

    $backfillUserPhoto = $pdo->exec("
        UPDATE users u
        INNER JOIN student_profiles sp ON (sp.user_id = u.id OR (u.email IS NOT NULL AND u.email != '' AND sp.email = u.email))
        SET u.photo = sp.face_photo
        WHERE (u.photo IS NULL OR u.photo = '') AND sp.face_photo IS NOT NULL AND sp.face_photo != ''
    ");
    if ($backfillUserPhoto) $results[] = "✓ Backfilled user photo from student face_photo for {$backfillUserPhoto} user(s)";

    $dirs = [
        __DIR__ . '/uploads',
        __DIR__ . '/uploads/gov_ids',
        __DIR__ . '/uploads/company_logos',
        __DIR__ . '/uploads/documents',
        __DIR__ . '/uploads/journal_photos',
    ];
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            $results[] = "✓ Created directory: " . basename($dir);
        } else {
            $results[] = "→ Directory exists: " . basename($dir);
        }
    }

    jsonSuccess([
        'status' => 'Migration complete',
        'total' => count($results),
        'migrations' => $results
    ]);

} catch (PDOException $e) {
    jsonError('Migration error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
