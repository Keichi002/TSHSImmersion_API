-- =========================================================================
-- DepEd Work Immersion Portal: Supervisor Verification Schema
-- =========================================================================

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
