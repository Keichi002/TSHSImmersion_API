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
        CREATE TABLE IF NOT EXISTS evaluations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_name VARCHAR(255) NOT NULL,
            username VARCHAR(50) NULL,
            company_name VARCHAR(255) NULL,
            supervisor_score DECIMAL(5,2) DEFAULT 0.00,
            teacher_score DECIMAL(5,2) DEFAULT 0.00,
            final_grade DECIMAL(5,2) DEFAULT 0.00,
            status ENUM('pending', 'evaluating', 'completed') DEFAULT 'completed',
            remarks TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN username VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN company_name VARCHAR(255) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN supervisor_score DECIMAL(5,2) DEFAULT 0.00"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN teacher_score DECIMAL(5,2) DEFAULT 0.00"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN final_grade DECIMAL(5,2) DEFAULT 0.00"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN status ENUM('pending', 'evaluating', 'completed') DEFAULT 'completed'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN remarks TEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN school_year VARCHAR(20) DEFAULT '2026-2027'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN semester VARCHAR(20) DEFAULT '1st Semester'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE evaluations ADD COLUMN section VARCHAR(50) DEFAULT NULL"); } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $sessionUser = requireAuth(['student', 'teacher', 'supervisor', 'admin']);
        $authRole = strtolower($sessionUser['role'] ?? '');
        $authUsername = $sessionUser['username'] ?? '';

        $username = trim($_GET['username'] ?? '');

        if ($authRole === 'student') {
            $username = $authUsername;
        }
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['studentId']) ? (int)$_GET['studentId'] : 0);
        $teacherUser = trim($_GET['teacher_username'] ?? ($_GET['teacher'] ?? ''));
        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
        $companyName = trim($_GET['company'] ?? ($_GET['company_name'] ?? ''));

        $query = 'SELECT * FROM evaluations';
        $params = [];
        $conditions = [];

        if ($studentId > 0) {
            $conditions[] = '(username = (SELECT username FROM users WHERE id = ?) OR student_name = (SELECT full_name FROM users WHERE id = ?))';
            $params[] = $studentId;
            $params[] = $studentId;
        } elseif ($username !== '') {
            $conditions[] = '(username = ? OR student_name = ? OR username IN (SELECT username FROM users WHERE email = ?))';
            $params[] = $username;
            $params[] = $username;
            $params[] = $username;
        }

        if ($teacherId > 0 || $teacherUser !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser);
            if ($tCtx['isMonitor']) {
                [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $tCtx, $pdo);
                $conditions[] = "(
                    username IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles sp WHERE sp.user_id IS NOT NULL AND ({$monSql})))
                    OR username IN (SELECT email FROM student_profiles sp WHERE sp.email IS NOT NULL AND sp.email != '' AND ({$monSql}))
                    OR student_name IN (SELECT full_name FROM student_profiles sp WHERE sp.full_name IS NOT NULL AND sp.full_name != '' AND ({$monSql}))
                )";
                $params = array_merge($params, $monParams, $monParams, $monParams);
            } else {
                [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql('sp', $tCtx, $pdo);
                $spTeacherPred = "((sp.teacher_id = ? AND ? > 0) OR LOWER(TRIM(COALESCE(sp.teacher_username, \"\"))) = LOWER(TRIM(?)) OR ({$monFallbackSql}))";
                $spParams = array_merge([$teacherId, $teacherId, $teacherUser], $monFallbackParams);
                $conditions[] = "(
                    username IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles sp WHERE sp.user_id IS NOT NULL AND {$spTeacherPred}))
                    OR username IN (SELECT email FROM student_profiles sp WHERE sp.email IS NOT NULL AND sp.email != '' AND {$spTeacherPred})
                    OR student_name IN (SELECT full_name FROM student_profiles sp WHERE sp.full_name IS NOT NULL AND sp.full_name != '' AND {$spTeacherPred})
                )";
                $params = array_merge($params, $spParams, $spParams, $spParams);
            }
        }

        if ($companyName !== '') {
            $conditions[] = 'company_name = ?';
            $params[] = $companyName;
        }

        $schoolYear = trim($_GET['school_year'] ?? ($_GET['schoolYear'] ?? ''));
        $semester   = trim($_GET['semester'] ?? '');
        $section    = trim($_GET['section'] ?? '');
        if ($schoolYear !== '' && strtolower($schoolYear) !== 'all') {
            $conditions[] = 'school_year = ?';
            $params[] = $schoolYear;
        }
        if ($semester !== '' && strtolower($semester) !== 'all') {
            $conditions[] = 'semester = ?';
            $params[] = $semester;
        }
        if ($section !== '' && strtolower($section) !== 'all') {
            $conditions[] = 'section = ?';
            $params[] = $section;
        }

        if (!empty($conditions)) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $query .= ' ORDER BY updated_at DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = array_map(function($r) {
            return [
                'id' => (int)$r['id'],
                'studentName' => $r['student_name'],
                'username' => $r['username'] ?? '',
                'companyName' => $r['company_name'] ?? '',
                'supervisorScore' => (float)($r['supervisor_score'] ?? 0),
                'teacherScore' => (float)($r['teacher_score'] ?? 0),
                'finalGrade' => (float)($r['final_grade'] ?? 0),
                'status' => $r['status'] ?? 'completed',
                'remarks' => $r['remarks'] ?? '',
                'schoolYear' => $r['school_year'] ?? null,
                'school_year' => $r['school_year'] ?? null,
                'semester' => $r['semester'] ?? null,
                'updatedAt' => $r['updated_at'] ?? date('Y-m-d H:i:s')
            ];
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $actor = requireAuth(['teacher', 'supervisor', 'admin']);
        $input = getJsonInput();
        $studentName = trim($input['studentName'] ?? '');
        $username = trim($input['username'] ?? '');
        $companyName = trim($input['companyName'] ?? '');
        $remarks = trim($input['remarks'] ?? 'Performance evaluation updated.');

        if ($studentName === '') {
            jsonError('Student name is required.');
        }

        $studentId = isset($input['studentId']) ? (int)$input['studentId'] : 0;
        if ($studentId <= 0) {
            $stLookup = $pdo->prepare("SELECT id, full_name, email FROM student_profiles WHERE full_name = ? OR email = ? OR email LIKE ? LIMIT 1");
            $stLookup->execute([$studentName, $username, "%{$username}%"]);
            $stFound = $stLookup->fetch(PDO::FETCH_ASSOC);
            if ($stFound) {
                $studentId = (int)$stFound['id'];
            }
        }
        if ($studentId <= 0) {
            $uLookup = $pdo->prepare("SELECT id FROM users WHERE username = ? OR full_name = ? LIMIT 1");
            $uLookup->execute([$username, $studentName]);
            $uFound = $uLookup->fetch(PDO::FETCH_ASSOC);
            if ($uFound) {
                $studentId = (int)$uFound['id'];
            }
        }

        $actor = actorFromRequest($input);
        $evalEligibility = evaluateStudentEvaluationEligibility($pdo, [
            'student_id'   => (int)($input['studentId'] ?? ($input['student_id'] ?? 0)),
            'student_name' => $studentName,
            'username'     => $username,
        ]);
        if (empty($evalEligibility['eligible'])) {
            $missingDesc = implode('; ', $evalEligibility['missing'] ?? ['Incomplete requirements']);
            logAudit($pdo, $actor['username'], $actor['userId'] ?? null, 'LOCKED_EVALUATION_BLOCKED', 'evaluation', (int)($input['studentId'] ?? 0), 'failed', "Evaluation blocked for {$studentName} until completion: {$missingDesc}");
            jsonError("Evaluation locked: learner must complete all immersion requirements first ({$missingDesc}).", 403);
        }
        $evaluatorId = $actor['userId'] ? (int)$actor['userId'] : 2;
        $evaluatorName = $actor['username'] ? $actor['username'] : 'Coordinator';

        if ($username !== '') {
            $stmt = $pdo->prepare('SELECT id, supervisor_score, teacher_score, final_grade, status FROM evaluations WHERE student_name = ? OR username = ? OR student_id = ? LIMIT 1');
            $stmt->execute([$studentName, $username, $studentId]);
        } else {
            $stmt = $pdo->prepare('SELECT id, supervisor_score, teacher_score, final_grade, status FROM evaluations WHERE student_name = ? OR student_id = ? LIMIT 1');
            $stmt->execute([$studentName, $studentId]);
        }
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        $existingSupervisorScore = $existing ? (float)($existing['supervisor_score'] ?? 0) : 0.0;
        $existingTeacherScore = $existing ? (float)($existing['teacher_score'] ?? 0) : 0.0;

        if (isset($input['supervisorScore'])) {
            $supervisorScore = (float)$input['supervisorScore'];
        } else {
            $supervisorScore = $existingSupervisorScore;
        }

        if (isset($input['teacherScore'])) {
            $teacherScore = (float)$input['teacherScore'];
        } else {
            $teacherScore = $existingTeacherScore;
        }

        if ($supervisorScore > 0 && $teacherScore > 0) {
            $finalGrade = ($supervisorScore * 0.6) + ($teacherScore * 0.4);
            $status = 'completed';
        } elseif ($supervisorScore > 0 || $teacherScore > 0) {
            $finalGrade = ($supervisorScore * 0.6) + ($teacherScore * 0.4);
            $status = 'evaluating';
        } else {
            $finalGrade = 0.0;
            $status = 'pending';
        }

        if ($existing) {
            $id = (int)$existing['id'];
            $updateStmt = $pdo->prepare(
                'UPDATE evaluations SET student_name = ?, username = ?, company_name = ?, supervisor_score = ?, teacher_score = ?, final_grade = ?, status = ?, remarks = ?, evaluator_id = ?, evaluator_name = ? WHERE id = ?'
            );
            $updateStmt->execute([$studentName, $username, $companyName, $supervisorScore, $teacherScore, $finalGrade, $status, $remarks, $evaluatorId, $evaluatorName, $id]);
        } else {
            $insertStmt = $pdo->prepare(
                'INSERT INTO evaluations (student_id, student_name, evaluator_id, evaluator_name, evaluator_role, username, company_name, supervisor_score, teacher_score, final_grade, status, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $evaluatorRole = $actor['role'] ?? 'teacher';
            $insertStmt->execute([$studentId ?: null, $studentName, $evaluatorId, $evaluatorName, $evaluatorRole, $username, $companyName, $supervisorScore, $teacherScore, $finalGrade, $status, $remarks]);
            $id = (int)$pdo->lastInsertId();
        }

        logAudit($pdo, $actor['username'], $actor['userId'], 'Graded Final Immersion Evaluation', 'evaluation', $id, 'success', "Recorded evaluation for {$studentName} (Supervisor: {$supervisorScore}%, Teacher: {$teacherScore}%, Final Grade: {$finalGrade}%)");

        $targetUser = $username;
        if (empty($targetUser)) {
            $stStmt = $pdo->prepare('SELECT email, username FROM student_profiles WHERE full_name = ? LIMIT 1');
            $stStmt->execute([$studentName]);
            $st = $stStmt->fetch(PDO::FETCH_ASSOC);
            $targetUser = $st['username'] ?? ($st['email'] ?? '');
        }
        if ($targetUser !== '') {
            createNotification(
                $pdo,
                $targetUser,
                'student',
                'evaluation_posted',
                'Performance Evaluation Posted',
                "A performance evaluation has been posted for you (Final Grade: {$finalGrade}%).",
                $id
            );
        }

        logActivity($pdo, $actor['username'], 'evaluation', 'evaluation_sealed', 'Evaluation updated', "Evaluation updated for {$studentName} ({$finalGrade}%)", $id);

        jsonSuccess([
            'id' => $id,
            'studentName' => $studentName,
            'supervisorScore' => $supervisorScore,
            'teacherScore' => $teacherScore,
            'finalGrade' => $finalGrade,
            'status' => $status
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    handleDatabaseException($e, 'Evaluation operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
