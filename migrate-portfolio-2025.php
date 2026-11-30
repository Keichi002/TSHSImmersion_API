<?php
// Portfolio 2025 Database Migration
require_once __DIR__ . '/config/database.php';

$pdo = getConnection();
echo "Starting Portfolio 2025 Migration...\n";

// 1. Create portfolio_activities table
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `portfolio_activities` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `activity_number` INT NOT NULL,
        `activity_title` VARCHAR(255) NOT NULL,
        `student_id` INT NOT NULL,
        `student_name` VARCHAR(255) NOT NULL,
        `username` VARCHAR(50) NOT NULL,
        `content` LONGTEXT NULL,
        `media_urls` LONGTEXT NULL,
        `status` ENUM('draft', 'submitted', 'reviewed', 'approved', 'returned') NOT NULL DEFAULT 'draft',
        `teacher_remarks` TEXT NULL,
        `reviewed_by` VARCHAR(100) NULL,
        `reviewed_at` TIMESTAMP NULL DEFAULT NULL,
        `submitted_at` TIMESTAMP NULL DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_student_activity` (`student_id`, `activity_number`),
        INDEX `idx_act_user` (`username`),
        INDEX `idx_act_num` (`activity_number`),
        INDEX `idx_act_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
echo "✓ portfolio_activities table verified.\n";

// 2. Add AM/PM columns to dtr_records
$dtrCols = [
    "ALTER TABLE `dtr_records` ADD COLUMN `am_time_in` TIME NULL",
    "ALTER TABLE `dtr_records` ADD COLUMN `am_time_out` TIME NULL",
    "ALTER TABLE `dtr_records` ADD COLUMN `pm_time_in` TIME NULL",
    "ALTER TABLE `dtr_records` ADD COLUMN `pm_time_out` TIME NULL"
];
foreach ($dtrCols as $sql) {
    try { $pdo->exec($sql); echo "✓ Added DTR AM/PM column\n"; } catch (Throwable $e) {}
}

// 3. Add columns to accomplishment_reports for 10-day structure
$repCols = [
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `day_number` INT NULL",
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `username` VARCHAR(50) NULL",
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `how_accomplished` TEXT NULL",
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `challenges` TEXT NULL",
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `school_year` VARCHAR(20) DEFAULT '2026-2027'",
    "ALTER TABLE `accomplishment_reports` ADD COLUMN `semester` VARCHAR(20) DEFAULT '1st Semester'",
    "ALTER TABLE `accomplishment_reports` ADD UNIQUE KEY `uk_student_day` (`student_id`, `day_number`)"
];
foreach ($repCols as $sql) {
    try { $pdo->exec($sql); echo "✓ Added accomplishment_reports column/index\n"; } catch (Throwable $e) {}
}

// 4. Update teacher_evaluations to include all 12 competencies & remarks from Appendix F
$teachCols = [
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `nature_of_business` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `products_services` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `target_clientele` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `organizational_structure` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `company_rules` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `safety_quality` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `dtr_compliance` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `daily_journal` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `hands_on_performance` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `punctuality` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `grooming` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `behavior` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `raw_score` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `average_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `what_went_well` TEXT NULL",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `what_needs_improvement` TEXT NULL",
    "ALTER TABLE `teacher_evaluations` ADD COLUMN `feedback_overall` TEXT NULL"
];
foreach ($teachCols as $sql) {
    try { $pdo->exec($sql); echo "✓ Added teacher_evaluations column\n"; } catch (Throwable $e) {}
}

// 5. Update supervisor_evaluations to include remarks from Appendix F
$supCols = [
    "ALTER TABLE `supervisor_evaluations` ADD COLUMN `raw_score` INT NOT NULL DEFAULT 0",
    "ALTER TABLE `supervisor_evaluations` ADD COLUMN `average_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00",
    "ALTER TABLE `supervisor_evaluations` ADD COLUMN `what_went_well` TEXT NULL",
    "ALTER TABLE `supervisor_evaluations` ADD COLUMN `what_needs_improvement` TEXT NULL",
    "ALTER TABLE `supervisor_evaluations` ADD COLUMN `feedback_overall` TEXT NULL"
];
foreach ($supCols as $sql) {
    try { $pdo->exec($sql); echo "✓ Added supervisor_evaluations column\n"; } catch (Throwable $e) {}
}

// 6. Ensure document_types has all portfolio required documents
$requiredDocTypes = [
    ['Resume', 'all', 'required', 'pdf,doc,docx'],
    ['Application Letter', 'all', 'required', 'pdf,doc,docx'],
    ['Parental Consent', 'all', 'required', 'pdf,jpg,png'],
    ['Medical Certificate', 'all', 'required', 'pdf,jpg,png'],
    ['Insurance Policy', 'all', 'required', 'pdf,jpg,png'],
    ['Barangay Clearance', 'all', 'required', 'pdf,jpg,png'],
    ['Police Clearance', 'all', 'required', 'pdf,jpg,png'],
    ['Mayor\'s Clearance', 'all', 'required', 'pdf,jpg,png'],
    ['Certificate of Completion', 'all', 'required', 'pdf,jpg,png'],
    ['Daily Time Record (DTR)', 'all', 'required', 'pdf,jpg,png'],
    ['Work Immersion Proper Assessment Form', 'all', 'required', 'pdf,jpg,png']
];

$checkDocStmt = $pdo->prepare("SELECT id FROM document_types WHERE LOWER(TRIM(document_name)) = LOWER(?) LIMIT 1");
$insDocStmt = $pdo->prepare("INSERT INTO document_types (document_name, required_for, priority, allowed_file_types, status) VALUES (?, ?, ?, ?, 'active')");

foreach ($requiredDocTypes as [$name, $req, $pri, $types]) {
    $checkDocStmt->execute([$name]);
    if (!$checkDocStmt->fetchColumn()) {
        $insDocStmt->execute([$name, $req, $pri, $types]);
        echo "✓ Seeded document type: {$name}\n";
    }
}

echo "Migration completed successfully!\n";

// 7. Teacher-Created Activities System
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `teacher_activities` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `teacher_id` INT NOT NULL,
        `teacher_username` VARCHAR(50) NOT NULL,
        `title` VARCHAR(255) NOT NULL,
        `description` TEXT NULL,
        `response_type` ENUM('long_text','two_lists','choice_plus_text','photo_only') NOT NULL,
        `max_words` INT NULL,
        `answer_box_size` ENUM('small','medium','large') NOT NULL DEFAULT 'medium',
        `allow_images` TINYINT(1) NOT NULL DEFAULT 0,
        `image_limit` INT NOT NULL DEFAULT 1,
        `due_at` DATETIME NULL,
        `status` ENUM('active','hidden') NOT NULL DEFAULT 'active',
        `required_for_clearance` TINYINT(1) NOT NULL DEFAULT 0,
        `target_type` VARCHAR(50) NOT NULL DEFAULT 'all',
        `target_value` VARCHAR(255) NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_ta_teacher` (`teacher_username`),
        INDEX `idx_ta_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
echo "✓ teacher_activities table created.\n";

$taCols = [
    "ALTER TABLE `teacher_activities` ADD COLUMN `target_type` VARCHAR(50) NOT NULL DEFAULT 'all'",
    "ALTER TABLE `teacher_activities` ADD COLUMN `target_value` VARCHAR(255) NULL"
];
foreach ($taCols as $sql) {
    try { $pdo->exec($sql); echo "✓ Added teacher_activities column\n"; } catch (Throwable $e) {}
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `activity_submissions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `activity_id` INT NOT NULL,
        `student_id` INT NOT NULL,
        `student_username` VARCHAR(50) NOT NULL,
        `answer_text` LONGTEXT NULL,
        `status` ENUM('draft','submitted','needs_revision','approved') NOT NULL DEFAULT 'draft',
        `submitted_at` DATETIME NULL,
        `teacher_feedback` TEXT NULL,
        `reviewed_at` DATETIME NULL,
        `reviewed_by` VARCHAR(100) NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_student_activity_sub` (`student_id`, `activity_id`),
        FOREIGN KEY (`activity_id`) REFERENCES `teacher_activities`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
echo "✓ activity_submissions table created.\n";

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `activity_attachments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `submission_id` INT NOT NULL,
        `file_path` VARCHAR(500) NOT NULL,
        `original_name` VARCHAR(255) NOT NULL,
        `mime_type` VARCHAR(100) NOT NULL,
        `file_size` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`submission_id`) REFERENCES `activity_submissions`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
echo "✓ activity_attachments table created.\n";

$uploadDir = __DIR__ . '/uploads/activity_attachments/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}
echo "✓ activity_attachments directory ensured.\n";
