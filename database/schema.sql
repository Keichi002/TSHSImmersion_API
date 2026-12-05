-- ========================================================
-- TSHS Work Immersion Management System — Master Database Schema
-- Database: tshs_portal
-- Generated: 2026-08-24 00:51:03
-- Enforces 19 Foreign Key Integrity Constraints
-- ========================================================

SET FOREIGN_KEY_CHECKS=0;
CREATE DATABASE IF NOT EXISTS `tshs_portal` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `tshs_portal`;

-- --------------------------------------------------------
-- Table structure for table `academic_records`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `academic_records`;
CREATE TABLE `academic_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `strand_code` varchar(20) NOT NULL,
  `strand_name` varchar(100) NOT NULL,
  `section_name` varchar(50) NOT NULL,
  `school_year` varchar(20) NOT NULL DEFAULT '2026-2027',
  `required_hours` int(11) NOT NULL DEFAULT 80,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_strand` (`strand_code`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `accomplishment_journals`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `accomplishment_journals`;
CREATE TABLE `accomplishment_journals` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_name` varchar(255) NOT NULL,
  `username` varchar(50) NOT NULL,
  `company_name` varchar(255) DEFAULT NULL,
  `journal_date` date NOT NULL,
  `time_in` varchar(20) DEFAULT NULL,
  `time_out` varchar(20) DEFAULT NULL,
  `hours_rendered` decimal(5,2) DEFAULT 0.00,
  `tasks_completed` text NOT NULL,
  `skills_applied` text DEFAULT NULL,
  `problems_encountered` text DEFAULT NULL,
  `solutions_applied` text DEFAULT NULL,
  `reflection` text DEFAULT NULL,
  `photo_attachments` text DEFAULT NULL,
  `supervisor_remarks` text DEFAULT NULL,
  `teacher_remarks` text DEFAULT NULL,
  `status` enum('pending','approved','returned') DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_username` (`username`),
  KEY `idx_journal_date` (`journal_date`),
  KEY `idx_status` (`status`),
  CONSTRAINT `fk_journals_user` FOREIGN KEY (`username`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `accomplishment_reports`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `accomplishment_reports`;
CREATE TABLE `accomplishment_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `student_name` varchar(255) NOT NULL,
  `date` date NOT NULL,
  `content` text NOT NULL,
  `tasks_completed` text DEFAULT NULL,
  `hours_worked` decimal(5,2) NOT NULL DEFAULT 0.00,
  `status` enum('pending','approved','rejected','revision') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewer_name` varchar(255) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `attachment` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_date` (`date`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `activity_logs`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `activity_logs`;
CREATE TABLE `activity_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_username` varchar(100) NOT NULL,
  `actor_role` varchar(50) DEFAULT NULL,
  `event_type` varchar(100) NOT NULL,
  `title` varchar(255) NOT NULL,
  `detail` text NOT NULL,
  `related_id` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_actor` (`actor_username`),
  KEY `idx_event_type` (`event_type`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=44 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `admin_tasks`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `admin_tasks`;
CREATE TABLE `admin_tasks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `detail` text DEFAULT NULL,
  `due_date` varchar(50) DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `is_done` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_is_done` (`is_done`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `announcements`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `announcements`;
CREATE TABLE `announcements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `author_id` int(11) DEFAULT NULL,
  `author_name` varchar(255) NOT NULL,
  `author_role` varchar(50) NOT NULL DEFAULT 'admin',
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `audience` enum('all','students','teachers','supervisors') NOT NULL DEFAULT 'all',
  `status` enum('published','draft','scheduled') NOT NULL DEFAULT 'published',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `priority` varchar(50) NOT NULL DEFAULT 'General Notice',
  `created_by` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audience` (`audience`),
  KEY `idx_status` (`status`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `attendance`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `attendance`;
CREATE TABLE `attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `student_name` varchar(255) NOT NULL,
  `date` date NOT NULL,
  `check_in` time DEFAULT NULL,
  `check_out` time DEFAULT NULL,
  `hours` decimal(5,2) NOT NULL DEFAULT 0.00,
  `status` enum('present','absent','late','excused') NOT NULL DEFAULT 'present',
  `remarks` text DEFAULT NULL,
  `recorded_by` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_date` (`date`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `audit_logs`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `username` varchar(50) NOT NULL,
  `action` varchar(255) NOT NULL,
  `resource_type` varchar(50) DEFAULT NULL,
  `resource_id` int(11) DEFAULT NULL,
  `status` enum('success','failed') NOT NULL DEFAULT 'success',
  `ip_address` varchar(45) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_username` (`username`),
  KEY `idx_resource` (`resource_type`,`resource_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1070 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `company_transfers`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `company_transfers`;
CREATE TABLE `company_transfers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_name` varchar(255) NOT NULL,
  `username` varchar(50) NOT NULL,
  `current_company` varchar(255) DEFAULT NULL,
  `requested_company` varchar(255) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `justification` text NOT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_username` (`username`),
  KEY `idx_status` (`status`),
  CONSTRAINT `fk_transfers_user` FOREIGN KEY (`username`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `document_types`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `document_types`;
CREATE TABLE `document_types` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `document_name` varchar(255) NOT NULL,
  `required_for` varchar(255) NOT NULL DEFAULT 'all',
  `priority` varchar(50) NOT NULL DEFAULT 'required',
  `allowed_file_types` varchar(255) NOT NULL DEFAULT 'pdf,jpg,png',
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `dtr_records`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `dtr_records`;
CREATE TABLE `dtr_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_name` varchar(255) NOT NULL,
  `username` varchar(50) NOT NULL,
  `company_name` varchar(255) DEFAULT NULL,
  `shift_date` date NOT NULL,
  `time_in` time NOT NULL,
  `time_out` time DEFAULT NULL,
  `hours_rendered` decimal(5,2) DEFAULT 0.00,
  `location_in` varchar(255) DEFAULT NULL,
  `location_out` varchar(255) DEFAULT NULL,
  `supervisor_status` varchar(50) NOT NULL DEFAULT 'pending',
  `teacher_status` varchar(50) NOT NULL DEFAULT 'pending',
  `status` varchar(50) NOT NULL DEFAULT 'Present',
  `remarks` text DEFAULT NULL,
  `late_reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `student_id` int(11) DEFAULT NULL,
  `lrn` varchar(50) DEFAULT NULL,
  `section` varchar(50) DEFAULT NULL,
  `total_duration` varchar(50) DEFAULT NULL,
  `verification_method` varchar(50) NOT NULL DEFAULT 'facial_recognition',
  `teacher_id` int(11) DEFAULT NULL,
  `teacher_username` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_username` (`username`),
  KEY `idx_shift_date` (`shift_date`),
  KEY `idx_status` (`status`),
  KEY `idx_dtr_teacher_id` (`teacher_id`),
  KEY `idx_dtr_teacher_username` (`teacher_username`),
  KEY `fk_dtr_student` (`student_id`),
  CONSTRAINT `fk_dtr_student` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_dtr_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_dtr_user` FOREIGN KEY (`username`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `evaluations`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `evaluations`;
CREATE TABLE `evaluations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `student_name` varchar(255) NOT NULL,
  `evaluator_id` int(11) NOT NULL,
  `evaluator_name` varchar(255) NOT NULL,
  `evaluator_role` enum('teacher','supervisor') NOT NULL,
  `score` decimal(5,2) DEFAULT NULL,
  `rating` varchar(50) DEFAULT NULL,
  `comments` text DEFAULT NULL,
  `final_evaluation` text DEFAULT NULL,
  `period` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `username` varchar(50) DEFAULT NULL,
  `company_name` varchar(255) DEFAULT NULL,
  `supervisor_score` decimal(5,2) DEFAULT 0.00,
  `teacher_score` decimal(5,2) DEFAULT 0.00,
  `final_grade` decimal(5,2) DEFAULT 0.00,
  `remarks` text DEFAULT NULL,
  `status` enum('pending','evaluating','completed') DEFAULT 'completed',
  PRIMARY KEY (`id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_evaluator_role` (`evaluator_role`),
  KEY `fk_eval_evaluator` (`evaluator_id`),
  CONSTRAINT `fk_eval_evaluator` FOREIGN KEY (`evaluator_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_eval_student` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `files`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `files`;
CREATE TABLE `files` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` varchar(50) NOT NULL,
  `category` varchar(100) NOT NULL,
  `document_name` varchar(255) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_type` varchar(100) NOT NULL,
  `file_size` int(10) unsigned NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `student_id` int(11) DEFAULT NULL,
  `student_name` varchar(255) DEFAULT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `teacher_username` varchar(50) DEFAULT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  `remarks` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_category` (`category`),
  KEY `idx_status` (`status`),
  KEY `idx_files_student_id` (`student_id`),
  KEY `idx_files_teacher_id` (`teacher_id`),
  KEY `idx_files_teacher_username` (`teacher_username`),
  CONSTRAINT `fk_files_student` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_files_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_files_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=40 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `flagged_attendance`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `flagged_attendance`;
CREATE TABLE `flagged_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dtr_record_id` int(11) DEFAULT NULL,
  `student_id` int(11) DEFAULT NULL,
  `student_name` varchar(255) NOT NULL,
  `username` varchar(50) DEFAULT NULL,
  `flagged_by` varchar(100) NOT NULL,
  `reason` text NOT NULL,
  `time_in` varchar(50) DEFAULT NULL,
  `time_out` varchar(50) DEFAULT NULL,
  `hours` decimal(5,2) DEFAULT 0.00,
  `status` enum('pending','reviewed') NOT NULL DEFAULT 'pending',
  `shift_date` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_student_name` (`student_name`),
  KEY `idx_username` (`username`),
  KEY `idx_flagged_by` (`flagged_by`),
  KEY `idx_status` (`status`),
  KEY `fk_flagged_dtr` (`dtr_record_id`),
  CONSTRAINT `fk_flagged_dtr` FOREIGN KEY (`dtr_record_id`) REFERENCES `dtr_records` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `notifications`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `role` varchar(50) DEFAULT NULL,
  `type` varchar(100) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `related_id` varchar(100) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notif_username` (`username`),
  KEY `idx_notif_role` (`role`),
  KEY `idx_notif_is_read` (`is_read`),
  KEY `idx_notif_type` (`type`),
  KEY `idx_notif_created_at` (`created_at`),
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`username`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `partners`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `partners`;
CREATE TABLE `partners` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_name` varchar(255) NOT NULL,
  `address` varchar(500) DEFAULT NULL,
  `contact_person` varchar(255) DEFAULT NULL,
  `contact_number` varchar(50) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `slots_available` int(10) unsigned NOT NULL DEFAULT 0,
  `moa_status` enum('active','expired','pending') NOT NULL DEFAULT 'pending',
  `date_signed` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_moa_status` (`moa_status`),
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `student_assignments`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `student_assignments`;
CREATE TABLE `student_assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) DEFAULT NULL,
  `student_name` varchar(255) NOT NULL,
  `partner_id` int(11) DEFAULT NULL,
  `partner_name` varchar(255) NOT NULL,
  `coordinator_id` int(11) DEFAULT NULL,
  `coordinator_name` varchar(255) NOT NULL,
  `status` enum('assigned','active','completed','withdrawn') NOT NULL DEFAULT 'assigned',
  `notes` text DEFAULT NULL,
  `assigned_date` date NOT NULL DEFAULT curdate(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_partner_id` (`partner_id`),
  KEY `idx_status` (`status`),
  CONSTRAINT `fk_assign_partner` FOREIGN KEY (`partner_id`) REFERENCES `partners` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_assign_student` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `student_faces`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `student_faces`;
CREATE TABLE `student_faces` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `student_name` varchar(255) NOT NULL,
  `face_descriptor` mediumtext NOT NULL,
  `face_photo` mediumtext DEFAULT NULL,
  `registered_by` varchar(50) DEFAULT 'system',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_student_id` (`student_id`),
  CONSTRAINT `fk_faces_student` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_faces_user` FOREIGN KEY (`username`) REFERENCES `users` (`username`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `student_profiles`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `student_profiles`;
CREATE TABLE `student_profiles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `full_name` varchar(255) NOT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `suffix` varchar(20) DEFAULT NULL,
  `lrn` varchar(50) NOT NULL,
  `track` varchar(100) NOT NULL,
  `section` varchar(50) DEFAULT 'A',
  `school_year` varchar(50) DEFAULT '2026-2027',
  `company_assignment` varchar(255) DEFAULT NULL,
  `shift_start_time` time NOT NULL DEFAULT '08:00:00',
  `contact_number` varchar(50) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `dob` varchar(50) DEFAULT NULL,
  `gender` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `guardian` varchar(255) DEFAULT NULL,
  `guardian_contact` varchar(50) DEFAULT NULL,
  `photo` longtext DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `face_descriptor` mediumtext DEFAULT NULL,
  `face_photo` mediumtext DEFAULT NULL,
  `face_registered_at` timestamp NULL DEFAULT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `teacher_username` varchar(50) DEFAULT NULL,
  `teacher_name` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lrn` (`lrn`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_track` (`track`),
  KEY `idx_status` (`status`),
  KEY `idx_teacher_id` (`teacher_id`),
  KEY `idx_teacher_username` (`teacher_username`),
  CONSTRAINT `fk_profile_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `supervisor_feedback`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `supervisor_feedback`;
CREATE TABLE `supervisor_feedback` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `supervisor_id` int(11) DEFAULT NULL,
  `supervisor_name` varchar(255) NOT NULL,
  `student_id` int(11) DEFAULT NULL,
  `student_name` varchar(255) NOT NULL,
  `type` enum('feedback','rating') NOT NULL DEFAULT 'feedback',
  `feedback_type` varchar(50) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `punctuality` int(10) unsigned DEFAULT 0,
  `quality` int(10) unsigned DEFAULT 0,
  `communication` int(10) unsigned DEFAULT 0,
  `total_score` int(10) unsigned DEFAULT 0,
  `send_to_student` tinyint(1) DEFAULT 1,
  `send_to_teacher` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_supervisor_id` (`supervisor_id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_type` (`type`),
  CONSTRAINT `fk_feedback_stud` FOREIGN KEY (`student_id`) REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_feedback_sup` FOREIGN KEY (`supervisor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `system_settings`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `system_settings`;
CREATE TABLE `system_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `academic_year` varchar(20) NOT NULL DEFAULT '2026-2027',
  `required_hours` int(11) NOT NULL DEFAULT 80,
  `required_documents` text DEFAULT NULL,
  `notifications_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `core_system_version` varchar(20) NOT NULL DEFAULT '2.4.1',
  `last_sql_backup` datetime DEFAULT NULL,
  `system_state` varchar(50) NOT NULL DEFAULT 'Operational',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `tracks`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `tracks`;
CREATE TABLE `tracks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `track_head` varchar(255) DEFAULT NULL,
  `available_slots` int(10) unsigned NOT NULL DEFAULT 0,
  `student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `avg_grade` decimal(5,2) NOT NULL DEFAULT 0.00,
  `completion_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `at_risk_count` int(10) unsigned NOT NULL DEFAULT 0,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `users`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `full_name` varchar(255) NOT NULL,
  `username` varchar(50) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `contact_number` varchar(50) DEFAULT NULL,
  `photo` longtext DEFAULT NULL,
  `role` enum('admin','teacher','student','supervisor') NOT NULL,
  `company_assignment` varchar(255) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive','suspended') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `idx_role` (`role`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=54 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `student_roster_imports`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `student_roster_imports`;
CREATE TABLE `student_roster_imports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `teacher_username` varchar(50) NOT NULL,
  `full_name` varchar(255) NOT NULL,
  `lrn` varchar(50) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `is_claimed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_teacher_id` (`teacher_id`),
  KEY `idx_full_name` (`full_name`),
  UNIQUE KEY `uk_teacher_lrn` (`teacher_id`, `lrn`),
  CONSTRAINT `fk_roster_teacher` FOREIGN KEY (`teacher_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `student_information_sheets`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `student_information_sheets`;
CREATE TABLE `student_information_sheets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `date_of_birth` varchar(50) DEFAULT NULL,
  `place_of_birth` varchar(255) DEFAULT NULL,
  `father_name` varchar(255) DEFAULT NULL,
  `mother_name` varchar(255) DEFAULT NULL,
  `guardian_name` varchar(255) DEFAULT NULL,
  `permanent_address` text DEFAULT NULL,
  `email_address` varchar(255) DEFAULT NULL,
  `cellphone_number` varchar(50) DEFAULT NULL,
  `religion` varchar(100) DEFAULT NULL,
  `allergies` varchar(255) DEFAULT NULL,
  `hobbies` varchar(255) DEFAULT NULL,
  `extracurricular_activities` text DEFAULT NULL,
  `self_description_word` varchar(255) DEFAULT NULL,
  `memorable_subject` text DEFAULT NULL,
  `career_path` text DEFAULT NULL,
  `life_philosophy` text DEFAULT NULL,
  `abroad_plans` text DEFAULT NULL,
  `dreams_ambitions` text DEFAULT NULL,
  `ambition_plan` text DEFAULT NULL,
  `immersion_expectations` text DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_student` (`student_id`),
  CONSTRAINT `fk_info_sheet_student` FOREIGN KEY (`student_id`)
    REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table structure for table `late_time_in_reasons`
-- --------------------------------------------------------
DROP TABLE IF EXISTS `late_time_in_reasons`;
CREATE TABLE `late_time_in_reasons` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `shift_date` date NOT NULL,
  `minutes_late` int(11) NOT NULL,
  `reason` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_student_date` (`student_id`, `shift_date`),
  CONSTRAINT `fk_late_reason_student` FOREIGN KEY (`student_id`)
    REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS=1;

