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
        CREATE TABLE IF NOT EXISTS portfolio_reflections (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            username VARCHAR(50) NOT NULL,
            reflection_text TEXT NOT NULL,
            school_year VARCHAR(20) DEFAULT '2026-2027',
            semester VARCHAR(20) DEFAULT '1st Semester',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_student_sy (student_id, school_year, semester)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    if ($method === 'GET') {
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
        $username = trim($_GET['username'] ?? '');
        $schoolYear = trim($_GET['school_year'] ?? '2026-2027');
        $semester = trim($_GET['semester'] ?? '1st Semester');

        if ($actorRole === 'student' || empty($username)) {
            $username = $username ?: ($sessionUser['username'] ?? '');
        }

        if ($studentId <= 0 && !empty($username)) {
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ? OR full_name = ? OR user_id IN (SELECT id FROM users WHERE username = ? OR email = ?) LIMIT 1');
            $stStmt->execute([$sessionUser['id'] ?? 0, $username, $username, $username, $username]);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        if ($studentId <= 0 && empty($username)) {
            jsonSuccess(null);
        }

        $query = 'SELECT * FROM portfolio_reflections WHERE ';
        $params = [];
        if ($studentId > 0) {
            $query .= 'student_id = ?';
            $params[] = $studentId;
        } else {
            $query .= 'username = ?';
            $params[] = $username;
        }

        if (!empty($schoolYear)) {
            $query .= ' AND school_year = ?';
            $params[] = $schoolYear;
        }
        if (!empty($semester)) {
            $query .= ' AND semester = ?';
            $params[] = $semester;
        }
        $query .= ' ORDER BY updated_at DESC LIMIT 1';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            jsonSuccess([
                'id' => (int)$row['id'],
                'studentId' => (int)$row['student_id'],
                'username' => $row['username'],
                'reflectionText' => $row['reflection_text'],
                'schoolYear' => $row['school_year'],
                'semester' => $row['semester'],
                'createdAt' => $row['created_at'],
                'updatedAt' => $row['updated_at']
            ]);
        } else {
            jsonSuccess(null);
        }
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $reflectionText = trim($input['reflectionText'] ?? ($input['reflection_text'] ?? ''));
        $schoolYear = trim($input['schoolYear'] ?? ($input['school_year'] ?? '2026-2027'));
        $semester = trim($input['semester'] ?? '1st Semester');
        $studentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
        $username = trim($input['username'] ?? '');

        if (empty($reflectionText)) {
            jsonError('Reflection text cannot be empty.', 400);
        }

        if ($actorRole === 'student' || empty($username)) {
            $username = $username ?: ($sessionUser['username'] ?? '');
        }

        if ($studentId <= 0 && !empty($username)) {
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ? OR full_name = ? OR user_id IN (SELECT id FROM users WHERE username = ? OR email = ?) LIMIT 1');
            $stStmt->execute([$sessionUser['id'] ?? 0, $username, $username, $username, $username]);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        if ($studentId <= 0) {
            $stStmt = $pdo->query('SELECT id, username FROM student_profiles LIMIT 1');
            $row = $stStmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $studentId = (int)$row['id'];
                if (empty($username)) $username = $row['username'] ?? 'student';
            }
        }
        $spHoursRef = ['id' => $studentId, 'username' => $username];
        try {
            $spRefStmt = $pdo->prepare('SELECT sp.*, u.username AS portal_username FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.id = ? LIMIT 1');
            $spRefStmt->execute([$studentId]);
            if ($spRefRow = $spRefStmt->fetch(PDO::FETCH_ASSOC)) {
                $spHoursRef = $spRefRow;
                if (empty($spHoursRef['portal_username']) && $username !== '') {
                    $spHoursRef['portal_username'] = $username;
                }
            }
        } catch (Throwable $e) {}

        if (!in_array($actorRole, ['admin', 'teacher'], true)) {
            $completedHours = getSingleStudentRenderedHours($pdo, $spHoursRef);
            if ($completedHours < 80.0) {
                $roundedHours = round($completedHours, 2);
                jsonError("My Reflection is locked until you have rendered at least 80 immersion hours ({$roundedHours} / 80 hours completed).", 403);
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO portfolio_reflections (student_id, username, reflection_text, school_year, semester)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE reflection_text = VALUES(reflection_text), updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([$studentId, $username, $reflectionText, $schoolYear, $semester]);

        logAudit($pdo, $username, $sessionUser['id'] ?? null, 'Saved Portfolio Reflection', 'portfolio_reflections', $studentId);

        // Notify Teacher and Supervisor of final reflection submission
        try {
            $spStmt = $pdo->prepare('SELECT full_name, teacher_username, company_assignment FROM student_profiles WHERE id = ? LIMIT 1');
            $spStmt->execute([$studentId]);
            $sp = $spStmt->fetch(PDO::FETCH_ASSOC);
            $stName = $sp['full_name'] ?? $username;
            $tUser = trim($sp['teacher_username'] ?? '');
            $comp = trim($sp['company_assignment'] ?? '');

            if (!empty($tUser)) {
                createNotification($pdo, $tUser, 'teacher', 'reflection_submitted', 'Reflection Submitted', "{$stName} submitted their Work Immersion Reflection essay.", $studentId);
            } else {
                $tList = $pdo->query("SELECT username FROM users WHERE role = 'teacher' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tList as $ft) {
                    createNotification($pdo, $ft, 'teacher', 'reflection_submitted', 'Reflection Submitted', "{$stName} submitted their Work Immersion Reflection essay.", $studentId);
                }
            }

            $supUsers = [];
            if (!empty($comp)) {
                $sStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (company_assignment = ? OR company_assignment LIKE ?)");
                $sStmt->execute([$comp, "%{$comp}%"]);
                $supUsers = $sStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            if (empty($supUsers)) {
                $supList = $pdo->query("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                $supUsers = $supList ?: [];
            }
            foreach ($supUsers as $sup) {
                createNotification($pdo, $sup, 'supervisor', 'reflection_submitted', 'Intern Reflection Submitted', "Intern {$stName} submitted their Work Immersion Reflection essay.", $studentId);
            }
        } catch (Throwable $e) {}

        jsonSuccess([
            'studentId' => $studentId,
            'username' => $username,
            'reflectionText' => $reflectionText,
            'schoolYear' => $schoolYear,
            'semester' => $semester
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
