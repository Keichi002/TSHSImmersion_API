<?php
require_once __DIR__ . '/config/database.php';

try {
    $pdo = getConnection();
    echo "Connected to database.\n";

    // 1. supervisor_verifications
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `supervisor_verifications` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `supervisor_user_id` INT NOT NULL UNIQUE,
          `first_name` VARCHAR(100) NULL,
          `middle_name` VARCHAR(100) NULL,
          `last_name` VARCHAR(100) NULL,
          `suffix` VARCHAR(20) NULL,
          `date_of_birth` DATE NULL,
          `sex` VARCHAR(30) NULL,
          `civil_status` VARCHAR(30) NULL,
          `citizenship` VARCHAR(50) DEFAULT 'Filipino',
          `tin_encrypted` TEXT NULL,
          `tin_last4` VARCHAR(4) NULL,
          `id_type` VARCHAR(100) NULL,
          `id_number_encrypted` TEXT NULL,
          `id_number_last4` VARCHAR(4) NULL,
          `id_expiry_date` DATE NULL,
          `id_no_expiry` TINYINT(1) DEFAULT 0,
          `issuing_authority` VARCHAR(150) NULL,
          `id_front_path` VARCHAR(255) NULL,
          `id_back_path` VARCHAR(255) NULL,
          `id_front_mime` VARCHAR(50) NULL,
          `id_back_mime` VARCHAR(50) NULL,
          `status` ENUM('draft', 'submitted', 'verified', 'returned') NOT NULL DEFAULT 'draft',
          `reviewer_remarks` TEXT NULL,
          `reviewed_by` INT NULL,
          `reviewed_at` DATETIME NULL,
          `submitted_at` DATETIME NULL,
          `consent_at` DATETIME NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          INDEX `idx_sv_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo "✓ supervisor_verifications created / verified.\n";

    // 2. supervisor_verification_audit_logs
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `supervisor_verification_audit_logs` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `verification_id` INT NULL,
          `actor_user_id` INT NOT NULL,
          `actor_username` VARCHAR(60) NOT NULL,
          `actor_role` VARCHAR(30) NOT NULL,
          `action` VARCHAR(60) NOT NULL,
          `details` TEXT NULL,
          `ip_address` VARCHAR(45) NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_sval_action` (`action`),
          INDEX `idx_sval_actor` (`actor_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo "✓ supervisor_verification_audit_logs created / verified.\n";

    // 3. supervisor_profiles
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `supervisor_profiles` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` int(11) DEFAULT NULL,
            `username` varchar(50) NOT NULL,
            `first_name` varchar(100) DEFAULT NULL,
            `middle_name` varchar(100) DEFAULT NULL,
            `last_name` varchar(100) DEFAULT NULL,
            `suffix` varchar(20) DEFAULT NULL,
            `birth_date` varchar(50) DEFAULT NULL,
            `age` varchar(10) DEFAULT NULL,
            `gender` varchar(20) DEFAULT 'Male',
            `civil_status` varchar(50) DEFAULT 'Single',
            `citizenship` varchar(50) DEFAULT 'Filipino',
            `tin` varchar(50) DEFAULT NULL,
            `gov_id_type` varchar(150) DEFAULT NULL,
            `gov_id_number` varchar(100) DEFAULT NULL,
            `gov_id_expiry` varchar(50) DEFAULT NULL,
            `gov_id_issuer` varchar(150) DEFAULT NULL,
            `id_front_photo` longtext DEFAULT NULL,
            `id_front_filename` varchar(255) DEFAULT NULL,
            `id_back_photo` longtext DEFAULT NULL,
            `id_back_filename` varchar(255) DEFAULT NULL,
            `id_verified` tinyint(1) NOT NULL DEFAULT 0,
            `id_verification_status` varchar(100) DEFAULT 'Pending Verification',
            `id_verification_agency` varchar(255) DEFAULT NULL,
            `id_verification_timestamp` varchar(100) DEFAULT NULL,
            `id_verification_notes` text DEFAULT NULL,
            `contact_number` varchar(50) DEFAULT NULL,
            `email` varchar(255) DEFAULT NULL,
            `address` text DEFAULT NULL,
            `company_name` varchar(255) DEFAULT NULL,
            `position` varchar(150) DEFAULT NULL,
            `department` varchar(150) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `username` (`username`),
            KEY `idx_sup_user_id` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo "✓ supervisor_profiles created / verified.\n";

    // 4. partner_supervisors
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `partner_supervisors` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `partner_id` INT NOT NULL,
          `supervisor_user_id` INT NOT NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_ps_partner` (`partner_id`),
          INDEX `idx_ps_user` (`supervisor_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    echo "✓ partner_supervisors created / verified.\n";

    // 5. users name components columns
    $cols = $pdo->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('first_name', $cols)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `first_name` VARCHAR(100) NULL AFTER `full_name`");
    }
    if (!in_array('middle_name', $cols)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `middle_name` VARCHAR(100) NULL AFTER `first_name`");
    }
    if (!in_array('last_name', $cols)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `last_name` VARCHAR(100) NULL AFTER `middle_name`");
    }
    if (!in_array('suffix', $cols)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `suffix` VARCHAR(20) NULL AFTER `last_name`");
    }
    echo "✓ users first_name, middle_name, last_name, suffix columns created / verified.\n";

    // Backfill existing users if empty
    $usersStmt = $pdo->query("SELECT id, full_name, first_name, last_name FROM users WHERE first_name IS NULL OR first_name = ''");
    $usersToUpdate = $usersStmt->fetchAll(PDO::FETCH_ASSOC);
    $upUserStmt = $pdo->prepare("UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, suffix = ? WHERE id = ?");
    $suffixList = ['jr.', 'jr', 'sr.', 'sr', 'ii', 'iii', 'iv', 'v', 'vi'];
    foreach ($usersToUpdate as $uRow) {
        $raw = trim($uRow['full_name'] ?? '');
        if ($raw === '') continue;
        $parts = preg_split('/\s+/', $raw);
        $sfx = '';
        if (count($parts) > 1) {
            $lastP = strtolower(rtrim(end($parts), '.'));
            if (in_array($lastP, $suffixList, true)) {
                $sfx = array_pop($parts);
            }
        }
        $fName = '';
        $mName = '';
        $lName = '';
        if (count($parts) === 1) {
            $fName = $parts[0];
        } elseif (count($parts) === 2) {
            $fName = $parts[0];
            $lName = $parts[1];
        } elseif (count($parts) === 3) {
            $fName = $parts[0];
            $mName = $parts[1];
            $lName = $parts[2];
        } else {
            $fName = implode(' ', array_slice($parts, 0, count($parts) - 2));
            $mName = $parts[count($parts) - 2];
            $lName = end($parts);
        }
        $upUserStmt->execute([$fName, $mName, $lName, $sfx, $uRow['id']]);
    }
    echo "✓ users name components backfilled.\n";

    echo "ALL MISSING TABLES MIGRATED SUCCESSFULLY!\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
