<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = getConnection();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_job_descriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            username VARCHAR(50) NOT NULL,
            job_title VARCHAR(255) DEFAULT NULL,
            job_description TEXT NOT NULL,
            company_name VARCHAR(255) DEFAULT NULL,
            school_year VARCHAR(20) DEFAULT '2026-2027',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_jd (student_id, school_year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    if ($method === 'GET') {
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
        $username = trim($_GET['username'] ?? '');

        if ($actorRole === 'student') {
            $username = $sessionUser['username'] ?? '';
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ? OR full_name = ? LIMIT 1');
            $stStmt->execute([$sessionUser['id'] ?? 0, $username, $sessionUser['fullName'] ?? '']);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        if ($studentId <= 0 && !empty($username)) {
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE email = ? OR full_name = ? LIMIT 1');
            $stStmt->execute([$username, $username]);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        if ($studentId <= 0) {
            jsonSuccess(null);
        }

        $stmt = $pdo->prepare('SELECT * FROM student_job_descriptions WHERE student_id = ? ORDER BY updated_at DESC LIMIT 1');
        $stmt->execute([$studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            
            $spStmt = $pdo->prepare('SELECT job_title, job_description, company_assignment FROM student_profiles WHERE id = ?');
            $spStmt->execute([$studentId]);
            $sp = $spStmt->fetch(PDO::FETCH_ASSOC);
            if ($sp && (!empty($sp['job_title']) || !empty($sp['job_description']))) {
                jsonSuccess([
                    'studentId' => $studentId,
                    'jobTitle' => $sp['job_title'] ?? '',
                    'jobDescription' => $sp['job_description'] ?? '',
                    'companyName' => $sp['company_assignment'] ?? '',
                    'schoolYear' => '2026-2027'
                ]);
            } else {
                jsonSuccess(null);
            }
        } else {
            jsonSuccess([
                'id' => (int)$row['id'],
                'studentId' => (int)$row['student_id'],
                'username' => $row['username'],
                'jobTitle' => $row['job_title'] ?? '',
                'jobDescription' => $row['job_description'] ?? '',
                'companyName' => $row['company_name'] ?? '',
                'schoolYear' => $row['school_year'] ?? '2026-2027',
                'createdAt' => $row['created_at'],
                'updatedAt' => $row['updated_at']
            ]);
        }
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $studentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
        $username = trim($input['username'] ?? '');
        $jobTitle = trim($input['jobTitle'] ?? ($input['job_title'] ?? ''));
        $jobDescription = trim($input['jobDescription'] ?? ($input['job_description'] ?? ''));
        $companyName = trim($input['companyName'] ?? ($input['company_name'] ?? ''));
        $schoolYear = trim($input['schoolYear'] ?? ($input['school_year'] ?? '2026-2027'));

        if ($studentId <= 0 && !empty($username)) {
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE email = ? OR full_name = ? LIMIT 1');
            $stStmt->execute([$username, $username]);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        if ($studentId <= 0) {
            jsonError('Valid student ID required.', 400);
        }

        $stmt = $pdo->prepare("
            INSERT INTO student_job_descriptions (student_id, username, job_title, job_description, company_name, school_year)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                job_title = VALUES(job_title),
                job_description = VALUES(job_description),
                company_name = VALUES(company_name),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([$studentId, $username, $jobTitle, $jobDescription, $companyName, $schoolYear]);

        try {
            $upProfile = $pdo->prepare("
                UPDATE student_profiles
                SET job_title = ?, job_description = ?
                WHERE id = ?
            ");
            $upProfile->execute([$jobTitle, $jobDescription, $studentId]);
        } catch (Throwable $e) {}

        logAudit($pdo, $username ?: 'admin', $sessionUser['id'] ?? null, 'Saved Student Job Description', 'student_job_descriptions', $studentId);

        jsonSuccess([
            'studentId' => $studentId,
            'jobTitle' => $jobTitle,
            'jobDescription' => $jobDescription,
            'companyName' => $companyName,
            'schoolYear' => $schoolYear
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
