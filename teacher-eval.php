<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const TEACHER_CRITERIA = [
    'nature_of_business',
    'products_services',
    'target_clientele',
    'organizational_structure',
    'company_rules',
    'safety_quality',
    'dtr_compliance',
    'daily_journal',
    'hands_on_performance',
    'punctuality',
    'grooming',
    'behavior',
];

const TEACHER_LEGACY_CRITERIA = [
    'curriculum_alignment',
    'journal_completeness',
    'requirements_compliance',
    'portfolio_presentation',
];

function computeTeacherScores(array $scores): array
{
    if (isset($scores['total_score']) || isset($scores['totalScore']) || isset($scores['score'])) {
        $provided = (float)($scores['total_score'] ?? ($scores['totalScore'] ?? ($scores['score'] ?? 0)));
        if ($provided > 0) {
            $averagePct = $provided;
            $rating = round($averagePct * 0.40, 2);
            return [
                'total_score' => $averagePct,
                'rating_40pct' => $rating,
                'raw_score' => (int)($averagePct * 1.2),
                'average_pct' => $averagePct
            ];
        }
    }

    // Check if 12 competencies were provided
    $sum12 = 0.0;
    $has12 = false;
    foreach (TEACHER_CRITERIA as $c) {
        if (isset($scores[$c])) {
            $has12 = true;
            $sum12 += max(0, min(10, (int)$scores[$c]));
        }
    }

    if ($has12) {
        $rawScore = (int)$sum12;
        $averagePct = round(($sum12 / 120.0) * 100.0, 2);
        $rating = round($averagePct * 0.40, 2);
        $total = $averagePct;
        return [
            'total_score' => $total,
            'rating_40pct' => $rating,
            'raw_score' => $rawScore,
            'average_pct' => $averagePct
        ];
    }

    // Fallback to legacy 4 criteria
    $sum = 0.0;
    foreach (TEACHER_LEGACY_CRITERIA as $c) {
        $sum += max(0, min(10, (int) ($scores[$c] ?? 0)));
    }
    $total = round($sum / count(TEACHER_LEGACY_CRITERIA), 2);
    $rating = round($total * 0.40, 2);
    return [
        'total_score' => $total,
        'rating_40pct' => $rating,
        'raw_score' => (int)($total * 12),
        'average_pct' => $total * 10.0
    ];
}

function mapTeacherEvalRow(array $row): array
{
    return [
        'id'                      => (int)   $row['id'],
        'studentId'               => (int)   $row['student_id'],
        'teacherId'               => (int)   $row['teacher_id'],
        'schoolYear'              =>         $row['school_year'],
        'semester'                =>         $row['semester'],
        
        'natureOfBusiness'        => (int)   ($row['nature_of_business'] ?? 0),
        'productsServices'        => (int)   ($row['products_services'] ?? 0),
        'targetClientele'         => (int)   ($row['target_clientele'] ?? 0),
        'organizationalStructure' => (int)   ($row['organizational_structure'] ?? 0),
        'companyRules'            => (int)   ($row['company_rules'] ?? 0),
        'safetyQuality'           => (int)   ($row['safety_quality'] ?? 0),
        'dtrCompliance'           => (int)   ($row['dtr_compliance'] ?? 0),
        'dailyJournal'            => (int)   ($row['daily_journal'] ?? 0),
        'handsOnPerformance'      => (int)   ($row['hands_on_performance'] ?? 0),
        'punctuality'             => (int)   ($row['punctuality'] ?? 0),
        'grooming'                => (int)   ($row['grooming'] ?? 0),
        'behavior'                => (int)   ($row['behavior'] ?? 0),
        
        'rawScore'                => (int)   ($row['raw_score'] ?? 0),
        'averagePct'              => (float) ($row['average_pct'] ?? 0),
        'totalScore'              => (float) $row['total_score'],
        'rating40pct'             => (float) $row['rating_40pct'],
        
        'whatWentWell'            =>         $row['what_went_well'] ?? null,
        'whatNeedsImprovement'    =>         $row['what_needs_improvement'] ?? null,
        'feedbackOverall'         =>         $row['feedback_overall'] ?? null,
        'comments'                =>         $row['comments'] ?? null,
        'status'                  =>         $row['status'],
        'submittedAt'             =>         $row['submitted_at'] ?? null,
        'createdAt'               =>         $row['created_at'],
        'updatedAt'               =>         $row['updated_at'],
    ];
}

function upsertFinalGradeTeacher(PDO $pdo, int $studentId, string $schoolYear, string $semester, float $teacherScore, float $teacherWeighted): void
{
    $stmt = $pdo->prepare(
        'SELECT id, supervisor_score, supervisor_weighted FROM final_grades WHERE student_id = ? AND school_year = ? AND semester = ?'
    );
    $stmt->execute([$studentId, $schoolYear, $semester]);
    $existing = $stmt->fetch();

    $supervisorScore    = $existing ? (float) $existing['supervisor_score'] : 0.0;
    $supervisorWeighted = $existing ? (float) $existing['supervisor_weighted'] : 0.0;
    $finalGrade         = round($supervisorWeighted + $teacherWeighted, 2);
    $isFinalized        = ($supervisorWeighted > 0 && $teacherWeighted > 0) ? 1 : 0;

    if ($existing) {
        $upd = $pdo->prepare("
            UPDATE final_grades
               SET teacher_score    = ?,
                   teacher_weighted = ?,
                   final_grade      = ?,
                   is_finalized     = ?,
                   updated_at       = NOW()
             WHERE id = ?
        ");
        $upd->execute([$teacherScore, $teacherWeighted, $finalGrade, $isFinalized, (int) $existing['id']]);
    } else {
        $ins = $pdo->prepare("
            INSERT INTO final_grades
                (student_id, school_year, semester, supervisor_score, supervisor_weighted, teacher_score, teacher_weighted, final_grade, is_finalized)
            VALUES (?, ?, ?, 0, 0, ?, ?, ?, ?)
        ");
        $ins->execute([$studentId, $schoolYear, $semester, $teacherScore, $teacherWeighted, $finalGrade, $isFinalized]);
    }
}

try {
    $pdo    = getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    $user = requireAuth(['admin', 'teacher', 'student']);
    $role = strtolower($user['role'] ?? 'guest');
    $actorId = (int) ($user['id'] ?? 0);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS teacher_evaluations (
            id                       INT AUTO_INCREMENT PRIMARY KEY,
            student_id               INT          NOT NULL,
            teacher_id               INT          NOT NULL,
            school_year              VARCHAR(20)  DEFAULT '2026-2027',
            semester                 VARCHAR(20)  DEFAULT '1st Semester',
            curriculum_alignment     INT          DEFAULT 0,
            journal_completeness     INT          DEFAULT 0,
            requirements_compliance  INT          DEFAULT 0,
            portfolio_presentation   INT          DEFAULT 0,
            total_score              DECIMAL(5,2) DEFAULT 0,
            rating_40pct             DECIMAL(5,2) DEFAULT 0,
            comments                 TEXT         DEFAULT NULL,
            status                   ENUM('draft','submitted') DEFAULT 'draft',
            submitted_at             TIMESTAMP    NULL DEFAULT NULL,
            created_at               TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at               TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_eval (student_id, teacher_id, school_year, semester)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS final_grades (
            id                  INT AUTO_INCREMENT PRIMARY KEY,
            student_id          INT          NOT NULL,
            school_year         VARCHAR(20)  NOT NULL DEFAULT '2026-2027',
            semester            VARCHAR(20)  NOT NULL DEFAULT '1st Semester',
            supervisor_score    DECIMAL(5,2) DEFAULT 0,
            supervisor_weighted DECIMAL(5,2) DEFAULT 0,
            teacher_score       DECIMAL(5,2) DEFAULT 0,
            teacher_weighted    DECIMAL(5,2) DEFAULT 0,
            final_grade         DECIMAL(5,2) DEFAULT 0,
            remarks             TEXT         DEFAULT NULL,
            computed_at         TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at          TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_student_sy_sem (student_id, school_year, semester)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if ($method === 'GET') {
        $studentId = isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0;

        if ($role === 'student') {
            
            $spStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? LIMIT 1');
            $spStmt->execute([$actorId]);
            $sp = $spStmt->fetch();
            if (!$sp && $studentId <= 0) {
                jsonError('Student profile not found.', 404);
            }
            $studentId = $sp ? (int) $sp['id'] : $studentId;
        }

        if ($studentId <= 0) {
            jsonError('student_id is required.');
        }

        $conditions = ['te.student_id = ?'];
        $params     = [$studentId];

        if ($role === 'teacher') {
            $conditions[] = 'te.teacher_id = ?';
            $params[]     = $actorId;
        }

        $where = implode(' AND ', $conditions);
        $stmt  = $pdo->prepare("
            SELECT te.*,
                   u.full_name  AS student_name,
                   u.username   AS student_username,
                   t.full_name  AS teacher_name
              FROM teacher_evaluations te
              LEFT JOIN users u ON u.id = te.student_id
              LEFT JOIN users t ON t.id = te.teacher_id
             WHERE {$where}
             ORDER BY te.updated_at DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $data = array_map(function (array $r): array {
            $mapped                   = mapTeacherEvalRow($r);
            $mapped['studentName']    = $r['student_name']    ?? null;
            $mapped['studentUsername']= $r['student_username'] ?? null;
            $mapped['teacherName']    = $r['teacher_name']    ?? null;
            return $mapped;
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST') {
        
        if (!in_array($role, ['admin', 'teacher'], true)) {
            jsonError('Only teachers and admins may submit teacher evaluations.', 403);
        }

        $input = getJsonInput();

        $studentId  = (int) ($input['student_id']  ?? ($input['studentId'] ?? 0));
        $studentName = trim($input['student_name'] ?? ($input['studentName'] ?? ''));
        $studentUser = trim($input['username']     ?? '');

        if ($studentId <= 0 && ($studentName !== '' || $studentUser !== '')) {
            $stLookup = $pdo->prepare('SELECT id FROM student_profiles WHERE full_name = ? OR email = ? OR email LIKE ? LIMIT 1');
            $stLookup->execute([$studentName, $studentUser, "%{$studentUser}%"]);
            $stFound = $stLookup->fetch(PDO::FETCH_ASSOC);
            if ($stFound) {
                $studentId = (int) $stFound['id'];
            } else {
                $uLookup = $pdo->prepare('SELECT id FROM users WHERE username = ? OR full_name = ? LIMIT 1');
                $uLookup->execute([$studentUser, $studentName]);
                $uFound = $uLookup->fetch(PDO::FETCH_ASSOC);
                if ($uFound) {
                    $studentId = (int) $uFound['id'];
                }
            }
        }

        $teacherId  = (int) ($input['teacher_id']  ?? ($input['teacherId'] ?? $actorId));
        $schoolYear = trim($input['school_year'] ?? ($input['schoolYear'] ?? '2026-2027'));
        $semester   = trim($input['semester']    ?? '1st Semester');
        $comments   = trim($input['comments']    ?? '');
        $status     = in_array($input['status'] ?? '', ['draft', 'submitted'], true)
                      ? $input['status']
                      : 'draft';

        if ($studentId <= 0) {
            jsonError('student_id is required.');
        }
        if ($teacherId <= 0) {
            jsonError('teacher_id is required (or log in as a teacher).');
        }

        if ($role === 'teacher' && $teacherId !== $actorId) {
            jsonError('Teachers may only submit evaluations under their own ID.', 403);
        }

        $evalEligibility = evaluateStudentEvaluationEligibility($pdo, [
            'student_id'   => $studentId,
            'student_name' => trim((string)($input['studentName'] ?? ($input['student_name'] ?? ''))),
            'username'     => trim((string)($input['username'] ?? '')),
        ]);
        if (empty($evalEligibility['eligible'])) {
            $missingDesc = implode('; ', $evalEligibility['missing'] ?? ['Incomplete requirements']);
            logAudit($pdo, $actor['username'], $actor['id'] ?? null, 'LOCKED_TEACHER_EVAL_BLOCKED', 'evaluation', $studentId, 'failed', "Teacher evaluation blocked until completion: {$missingDesc}");
            jsonError("Evaluation locked: learner must complete all immersion requirements first ({$missingDesc}).", 403);
        }

        $scores = [];
        foreach (TEACHER_CRITERIA as $criterion) {
            $camel  = lcfirst(str_replace('_', '', ucwords($criterion, '_')));
            $val    = $input[$criterion] ?? $input[$camel] ?? null;
            $scores[$criterion] = ($val !== null) ? max(0, min(10, (int) $val)) : 0;
        }

        $inputTotal = $input['total_score'] ?? ($input['totalScore'] ?? ($input['score'] ?? null));
        $scoreForCalc = $scores;
        if ($inputTotal !== null && (float)$inputTotal > 0) {
            $scoreForCalc['total_score'] = (float)$inputTotal;
            if (array_sum($scores) === 0) {
                $perCrit = (int)round((float)$inputTotal / 10);
                foreach (TEACHER_CRITERIA as $criterion) {
                    $scores[$criterion] = max(0, min(10, $perCrit));
                }
            }
        }

        $computed   = computeTeacherScores($scoreForCalc);
        $totalScore = $computed['total_score'];
        $rating40   = $computed['rating_40pct'];
        $submittedAt = ($status === 'submitted') ? date('Y-m-d H:i:s') : null;

        $chk = $pdo->prepare("
            SELECT id, status FROM teacher_evaluations
             WHERE student_id = ? AND teacher_id = ? AND school_year = ? AND semester = ?
        ");
        $chk->execute([$studentId, $teacherId, $schoolYear, $semester]);
        $existing = $chk->fetch();

        if ($existing) {
            $setClauses = implode(', ', array_map(fn($c) => "{$c} = ?", TEACHER_CRITERIA));
            $upd = $pdo->prepare("
                UPDATE teacher_evaluations
                   SET {$setClauses},
                       total_score  = ?,
                       rating_40pct = ?,
                       comments     = ?,
                       status       = ?,
                       submitted_at = COALESCE(submitted_at, ?)
                 WHERE id = ?
            ");
            $params = array_values($scores);
            array_push($params, $totalScore, $rating40, $comments ?: null, $status, $submittedAt, (int) $existing['id']);
            $upd->execute($params);
            $evalId      = (int) $existing['id'];
            $auditAction = 'Update Teacher Evaluation';
        } else {
            $criteriaFields       = implode(', ', TEACHER_CRITERIA);
            $criteriaPlaceholders = implode(', ', array_fill(0, count(TEACHER_CRITERIA), '?'));
            $ins = $pdo->prepare("
                INSERT INTO teacher_evaluations
                    (student_id, teacher_id, school_year, semester, {$criteriaFields},
                     total_score, rating_40pct, comments, status, submitted_at)
                VALUES (?, ?, ?, ?, {$criteriaPlaceholders}, ?, ?, ?, ?, ?)
            ");
            $params = [$studentId, $teacherId, $schoolYear, $semester];
            $params = array_merge($params, array_values($scores));
            array_push($params, $totalScore, $rating40, $comments ?: null, $status, $submittedAt);
            $ins->execute($params);
            $evalId      = (int) $pdo->lastInsertId();
            $auditAction = 'Create Teacher Evaluation';
        }

        if ($status === 'submitted') {
            upsertFinalGradeTeacher($pdo, $studentId, $schoolYear, $semester, $totalScore, $rating40);

            $fgStmt = $pdo->prepare(
                'SELECT final_grade FROM final_grades WHERE student_id = ? AND school_year = ? AND semester = ?'
            );
            $fgStmt->execute([$studentId, $schoolYear, $semester]);
            $finalGrade = (float) ($fgStmt->fetchColumn() ?? 0);

            $stuStmt = $pdo->prepare('SELECT username, full_name FROM users WHERE id = ?');
            $stuStmt->execute([$studentId]);
            $student = $stuStmt->fetch();
            if ($student) {
                createNotification(
                    $pdo,
                    $student['username'],
                    'student',
                    'evaluation_submitted',
                    'Teacher Evaluation Submitted',
                    "Your teacher has submitted an evaluation for {$schoolYear} {$semester}. "
                    . "Teacher score: {$totalScore}/10 (40% weighted: {$rating40}). "
                    . "Current combined final grade: {$finalGrade}.",
                    $evalId
                );
            }
        }

        logAudit(
            $pdo,
            $user['username'],
            $actorId ?: null,
            $auditAction,
            'teacher_evaluation',
            $evalId,
            'success',
            "Student #{$studentId} | Score: {$totalScore} | 40%: {$rating40} | Status: {$status}"
        );

        $fetch = $pdo->prepare('SELECT * FROM teacher_evaluations WHERE id = ?');
        $fetch->execute([$evalId]);
        jsonSuccess(mapTeacherEvalRow($fetch->fetch()));
    }

    jsonError('Method not allowed.', 405);

} catch (PDOException $e) {
    handleDatabaseException($e, 'Teacher evaluation operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
