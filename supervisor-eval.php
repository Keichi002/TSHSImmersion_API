<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const SUPERVISOR_CRITERIA = [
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

function computeSupervisorScores(array $scores): array
{
    $criteria = SUPERVISOR_CRITERIA;
    $sum      = 0.0;
    foreach ($criteria as $c) {
        $sum += max(0, min(10, (int) ($scores[$c] ?? 0)));
    }
    $rawScore = $sum;
    $maxPossible = count($criteria) * 10; // 120
    $total    = $maxPossible > 0 ? round(($rawScore / $maxPossible) * 100, 2) : 0;
    $rating   = $maxPossible > 0 ? round(($rawScore / $maxPossible) * 60, 2) : 0;
    return [
        'raw_score'   => $rawScore,
        'average_pct' => $total,
        'total_score' => $total,
        'rating_60pct'=> $rating
    ];
}

function mapSupervisorEvalRow(array $row): array
{
    return [
        'id'                    => (int)   $row['id'],
        'studentId'             => (int)   $row['student_id'],
        'supervisorId'          => (int)   $row['supervisor_id'],
        'schoolYear'            =>         $row['school_year'],
        'semester'              =>         $row['semester'],
        
        'natureOfBusiness'      => (int)   ($row['nature_of_business'] ?? 0),
        'productsServices'      => (int)   ($row['products_services'] ?? 0),
        'targetClientele'       => (int)   ($row['target_clientele'] ?? 0),
        'organizationalStructure'=> (int)  ($row['organizational_structure'] ?? 0),
        'companyRules'          => (int)   ($row['company_rules'] ?? 0),
        'safetyQuality'         => (int)   ($row['safety_quality'] ?? 0),
        'dtrCompliance'         => (int)   ($row['dtr_compliance'] ?? 0),
        'dailyJournal'          => (int)   ($row['daily_journal'] ?? 0),
        'handsOnPerformance'    => (int)   ($row['hands_on_performance'] ?? 0),
        'punctuality'           => (int)   ($row['punctuality'] ?? 0),
        'grooming'              => (int)   ($row['grooming'] ?? 0),
        'behavior'              => (int)   ($row['behavior'] ?? 0),
        
        'rawScore'              => (float) ($row['raw_score'] ?? $row['total_score'] ?? 0),
        'averagePct'            => (float) ($row['average_pct'] ?? $row['total_score'] ?? 0),
        'totalScore'            => (float) $row['total_score'],
        'rating60pct'           => (float) $row['rating_60pct'],
        
        'endorsement'           =>         $row['endorsement']  ?? null,
        'comments'              =>         $row['comments']     ?? null,
        'whatWentWell'          =>         $row['what_went_well'] ?? null,
        'whatNeedsImprovement'  =>         $row['what_needs_improvement'] ?? null,
        'feedbackOverall'       =>         $row['feedback_overall'] ?? null,
        'status'                =>         $row['status'],
        'submittedAt'           =>         $row['submitted_at'] ?? null,
        'createdAt'             =>         $row['created_at'],
        'updatedAt'             =>         $row['updated_at'],
    ];
}

function upsertFinalGradeSupervisor(PDO $pdo, int $studentId, string $schoolYear, string $semester, float $supervisorScore, float $supervisorWeighted): void
{
    $stmt = $pdo->prepare(
        'SELECT id, teacher_score, teacher_weighted FROM final_grades WHERE student_id = ? AND school_year = ? AND semester = ?'
    );
    $stmt->execute([$studentId, $schoolYear, $semester]);
    $existing = $stmt->fetch();

    $teacherScore    = $existing ? (float) $existing['teacher_score'] : 0.0;
    $teacherWeighted = $existing ? (float) $existing['teacher_weighted'] : 0.0;
    $finalGrade      = round($supervisorWeighted + $teacherWeighted, 2);
    $isFinalized     = ($supervisorWeighted > 0 && $teacherWeighted > 0) ? 1 : 0;

    if ($existing) {
        $upd = $pdo->prepare("
            UPDATE final_grades
               SET supervisor_score    = ?,
                   supervisor_weighted = ?,
                   final_grade         = ?,
                   is_finalized        = ?,
                   updated_at          = NOW()
             WHERE id = ?
        ");
        $upd->execute([$supervisorScore, $supervisorWeighted, $finalGrade, $isFinalized, (int) $existing['id']]);
    } else {
        $ins = $pdo->prepare("
            INSERT INTO final_grades (student_id, school_year, semester, supervisor_score, supervisor_weighted, teacher_score, teacher_weighted, final_grade, is_finalized)
            VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?)
        ");
        $ins->execute([$studentId, $schoolYear, $semester, $supervisorScore, $supervisorWeighted, $finalGrade, $isFinalized]);
    }
}

try {
    $pdo    = getConnection();
    $actor  = requireAuth(['admin', 'teacher', 'supervisor']);
    $method = $_SERVER['REQUEST_METHOD'];
    $role   = strtolower($actor['role'] ?? 'guest');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS supervisor_evaluations (
            id                      INT AUTO_INCREMENT PRIMARY KEY,
            student_id              INT          NOT NULL,
            supervisor_id           INT          NOT NULL,
            school_year             VARCHAR(20)  DEFAULT '2026-2027',
            semester                VARCHAR(20)  DEFAULT '1st Semester',
            nature_of_business      INT          DEFAULT 0,
            products_services       INT          DEFAULT 0,
            target_clientele        INT          DEFAULT 0,
            organizational_structure INT         DEFAULT 0,
            company_rules           INT          DEFAULT 0,
            safety_quality          INT          DEFAULT 0,
            dtr_compliance          INT          DEFAULT 0,
            daily_journal           INT          DEFAULT 0,
            hands_on_performance    INT          DEFAULT 0,
            punctuality             INT          DEFAULT 0,
            grooming                INT          DEFAULT 0,
            behavior                INT          DEFAULT 0,
            total_score             DECIMAL(5,2) DEFAULT 0,
            rating_60pct            DECIMAL(5,2) DEFAULT 0,
            endorsement             VARCHAR(255) DEFAULT NULL,
            comments                TEXT         DEFAULT NULL,
            status                  ENUM('draft','submitted') DEFAULT 'draft',
            submitted_at            TIMESTAMP    NULL DEFAULT NULL,
            created_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_eval (student_id, supervisor_id, school_year, semester)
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
        $conditions = [];
        $params     = [];

        if ($studentId > 0) {
            $conditions[] = 'se.student_id = ?';
            $params[]     = $studentId;
        }

        if ($role === 'supervisor') {
            $supCompany = trim($actor['company_assignment'] ?? ($actor['company'] ?? ''));
            if ($supCompany === '') {
                $uSup = $pdo->prepare("SELECT company_assignment FROM users WHERE id = ?");
                $uSup->execute([$actor['id'] ?? 0]);
                $supCompany = trim($uSup->fetchColumn() ?: '');
            }
            if ($studentId > 0) {
                $stChk = $pdo->prepare("SELECT company_assignment FROM student_profiles WHERE id = ? OR user_id = ?");
                $stChk->execute([$studentId, $studentId]);
                $stRow = $stChk->fetch(PDO::FETCH_ASSOC);
                if (!$stRow || empty($stRow['company_assignment']) || strcasecmp(trim($stRow['company_assignment']), $supCompany) !== 0) {
                    logAudit($pdo, $actor['username'], $actor['id'] ?? null, 'UNAUTHORIZED_APPRAISAL_VIEW', 'evaluation', $studentId, 'failed', "Supervisor attempted to view evaluation for unauthorized student #{$studentId}");
                    jsonError('Access Denied: You are not authorized to evaluate this student. Students must be deployed to your host company.', 403);
                }
            }
            $conditions[] = 'se.supervisor_id = ?';
            $params[]     = (int) ($actor['id'] ?? 0);
        }

        $where = !empty($conditions) ? ('WHERE ' . implode(' AND ', $conditions)) : '';
        $stmt  = $pdo->prepare("
            SELECT se.*,
                   u.full_name  AS student_name,
                   u.username   AS student_username,
                   sv.full_name AS supervisor_name
              FROM supervisor_evaluations se
              LEFT JOIN users u  ON u.id  = se.student_id
              LEFT JOIN users sv ON sv.id = se.supervisor_id
             {$where}
             ORDER BY se.updated_at DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $data = array_map(function (array $r): array {
            $mapped                  = mapSupervisorEvalRow($r);
            $mapped['studentName']   = $r['student_name']   ?? null;
            $mapped['studentUsername'] = $r['student_username'] ?? null;
            $mapped['supervisorName']= $r['supervisor_name'] ?? null;
            return $mapped;
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST') {
        $input = getJsonInput();

        $studentId    = (int) ($input['student_id']    ?? ($input['studentId'] ?? 0));
        $studentName  = trim($input['student_name']  ?? ($input['studentName'] ?? ''));
        $studentUser  = trim($input['username']      ?? '');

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

        $supervisorId = (int) ($input['supervisor_id'] ?? ($input['supervisorId'] ?? ($actor['id'] ?? 0)));
        $schoolYear   = trim($input['school_year'] ?? ($input['schoolYear'] ?? '2026-2027'));
        $semester     = trim($input['semester']    ?? '1st Semester');
        $endorsement  = trim($input['endorsement'] ?? '');
        $comments     = trim($input['comments']    ?? '');
        $status       = in_array($input['status'] ?? '', ['draft', 'submitted'], true)
                        ? $input['status']
                        : 'draft';

        if ($studentId <= 0) {
            jsonError('student_id is required.');
        }
        if ($supervisorId <= 0) {
            jsonError('supervisor_id is required (or log in as a supervisor).');
        }

        if ($role === 'supervisor') {
            if ($supervisorId !== (int) ($actor['id'] ?? 0)) {
                jsonError('Supervisors may only submit evaluations under their own ID.', 403);
            }
            $supCompany = trim($actor['company_assignment'] ?? ($actor['company'] ?? ''));
            if ($supCompany === '') {
                $uSup = $pdo->prepare("SELECT company_assignment FROM users WHERE id = ?");
                $uSup->execute([$actor['id'] ?? 0]);
                $supCompany = trim($uSup->fetchColumn() ?: '');
            }
            $stChk = $pdo->prepare("SELECT company_assignment FROM student_profiles WHERE id = ? OR user_id = ?");
            $stChk->execute([$studentId, $studentId]);
            $stRow = $stChk->fetch(PDO::FETCH_ASSOC);
            if (!$stRow || empty($stRow['company_assignment']) || strcasecmp(trim($stRow['company_assignment']), $supCompany) !== 0) {
                logAudit($pdo, $actor['username'], $actor['id'] ?? null, 'UNAUTHORIZED_APPRAISAL_ATTEMPT', 'evaluation', $studentId, 'failed', "Supervisor attempted to evaluate student #{$studentId} not assigned to {$supCompany}");
                jsonError('Access Denied: You can only evaluate students assigned to your host company.', 403);
            }
        }

        $evalEligibility = evaluateStudentEvaluationEligibility($pdo, [
            'student_id'   => $studentId,
            'student_name' => trim((string)($input['studentName'] ?? ($input['student_name'] ?? ''))),
            'username'     => trim((string)($input['username'] ?? '')),
        ]);
        if (empty($evalEligibility['eligible'])) {
            $missingDesc = implode('; ', $evalEligibility['missing'] ?? ['Incomplete requirements']);
            logAudit($pdo, $actor['username'], $actor['id'] ?? null, 'LOCKED_APPRAISAL_BLOCKED', 'evaluation', $studentId, 'failed', "Supervisor evaluation blocked until completion: {$missingDesc}");
            jsonError("Evaluation locked: learner must complete all immersion requirements first ({$missingDesc}).", 403);
        }

        $scores = [];
        foreach (SUPERVISOR_CRITERIA as $criterion) {
            
            $camel  = lcfirst(str_replace('_', '', ucwords($criterion, '_')));
            $val    = $input[$criterion] ?? $input[$camel] ?? 0;
            $scores[$criterion] = max(0, min(10, (int) $val));
        }

        $whatWentWell         = trim($input['what_went_well'] ?? ($input['whatWentWell'] ?? ''));
        $whatNeedsImprovement = trim($input['what_needs_improvement'] ?? ($input['whatNeedsImprovement'] ?? ''));
        $feedbackOverall      = trim($input['feedback_overall'] ?? ($input['feedbackOverall'] ?? ''));
        if (empty($comments) && !empty($feedbackOverall)) {
            $comments = $feedbackOverall;
        }

        $computed    = computeSupervisorScores($scores);
        $rawScore    = $computed['raw_score'];
        $averagePct  = $computed['average_pct'];
        $totalScore  = $computed['total_score'];
        $rating60pct = $computed['rating_60pct'];

        if (isset($input['total_score']) || isset($input['totalScore']) || isset($input['score'])) {
            $providedTotal = (float)($input['total_score'] ?? ($input['totalScore'] ?? ($input['score'] ?? 0)));
            if ($providedTotal > 0 && $rawScore == 0) {
                $totalScore = round($providedTotal, 2);
                $rawScore = $totalScore;
                $averagePct = $totalScore;
                $rating60pct = round($totalScore * 0.60, 2);
            }
        }
        $submittedAt = ($status === 'submitted') ? date('Y-m-d H:i:s') : null;

        $chk = $pdo->prepare("
            SELECT id FROM supervisor_evaluations
             WHERE student_id = ? AND supervisor_id = ? AND school_year = ? AND semester = ?
        ");
        $chk->execute([$studentId, $supervisorId, $schoolYear, $semester]);
        $existingId = $chk->fetchColumn();

        if ($existingId) {
            // Allow supervisor to update/re-evaluate when needed

            $setClauses = implode(', ', array_map(fn($c) => "{$c} = ?", SUPERVISOR_CRITERIA));
            $upd = $pdo->prepare("
                UPDATE supervisor_evaluations
                   SET {$setClauses},
                       raw_score              = ?,
                       average_pct            = ?,
                       total_score            = ?,
                       rating_60pct           = ?,
                       endorsement            = ?,
                       comments               = ?,
                       what_went_well         = ?,
                       what_needs_improvement = ?,
                       feedback_overall       = ?,
                       status                 = ?,
                       submitted_at           = COALESCE(submitted_at, ?)
                 WHERE id = ?
            ");
            $params = array_values($scores);
            array_push(
                $params,
                $rawScore,
                $averagePct,
                $totalScore,
                $rating60pct,
                $endorsement ?: null,
                $comments ?: null,
                $whatWentWell ?: null,
                $whatNeedsImprovement ?: null,
                $feedbackOverall ?: null,
                $status,
                $submittedAt,
                (int) $existingId
            );
            $upd->execute($params);
            $evalId = (int) $existingId;
            $auditAction = 'Update Supervisor Evaluation';
        } else {
            $criteriaFields = implode(', ', SUPERVISOR_CRITERIA);
            $criteriaPlaceholders = implode(', ', array_fill(0, count(SUPERVISOR_CRITERIA), '?'));
            $ins = $pdo->prepare("
                INSERT INTO supervisor_evaluations
                    (student_id, supervisor_id, school_year, semester, {$criteriaFields},
                     raw_score, average_pct, total_score, rating_60pct, endorsement, comments,
                     what_went_well, what_needs_improvement, feedback_overall, status, submitted_at)
                VALUES (?, ?, ?, ?, {$criteriaPlaceholders}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $params = [$studentId, $supervisorId, $schoolYear, $semester];
            $params = array_merge($params, array_values($scores));
            array_push(
                $params,
                $rawScore,
                $averagePct,
                $totalScore,
                $rating60pct,
                $endorsement ?: null,
                $comments ?: null,
                $whatWentWell ?: null,
                $whatNeedsImprovement ?: null,
                $feedbackOverall ?: null,
                $status,
                $submittedAt
            );
            $ins->execute($params);
            $evalId = (int) $pdo->lastInsertId();
            $auditAction = 'Create Supervisor Evaluation';
        }

        if ($status === 'submitted') {
            upsertFinalGradeSupervisor($pdo, $studentId, $schoolYear, $semester, $totalScore, $rating60pct);

            $stuStmt = $pdo->prepare('SELECT username, full_name FROM users WHERE id = ?');
            $stuStmt->execute([$studentId]);
            $student = $stuStmt->fetch();

            $evalStudentName = $student ? $student['full_name'] : ($studentName ?: 'Student Intern');
            $evalStudentUser = $student ? $student['username'] : ($studentUser ?: '');

            // Host partner company lookup
            $hostCompany = '';
            if ($supervisorId > 0) {
                $svComp = $pdo->prepare("SELECT company_assignment FROM users WHERE id = ?");
                $svComp->execute([$supervisorId]);
                $hostCompany = $svComp->fetchColumn() ?: '';
            }
            if (!$hostCompany) {
                $spComp = $pdo->prepare("SELECT company_assignment FROM student_profiles WHERE user_id = ? OR full_name = ? LIMIT 1");
                $spComp->execute([$studentId, $evalStudentName]);
                $hostCompany = $spComp->fetchColumn() ?: '';
            }

            // Upsert evaluations table for instant Teacher grading & student viewing
            try {
                $chkEval = $pdo->prepare("SELECT id, teacher_score, final_grade FROM evaluations WHERE student_name = ? OR username = ? LIMIT 1");
                $chkEval->execute([$evalStudentName, $evalStudentUser]);
                $evalRow = $chkEval->fetch(PDO::FETCH_ASSOC);
                $teacherScore = $evalRow ? (float)($evalRow['teacher_score'] ?? 0) : 0.0;
                $calculatedFinal = round(($totalScore * 0.6) + ($teacherScore * 0.4), 2);
                $evalStatus = ($teacherScore > 0) ? 'completed' : 'evaluating';

                if ($evalRow) {
                    $updEval = $pdo->prepare("UPDATE evaluations SET supervisor_score = ?, final_grade = ?, status = ?, remarks = ?, updated_at = NOW() WHERE id = ?");
                    $updEval->execute([$totalScore, $calculatedFinal, $evalStatus, $comments ?: ($feedbackOverall ?: 'Supervisor evaluation submitted.'), (int)$evalRow['id']]);
                } else {
                    $insEval = $pdo->prepare("INSERT INTO evaluations (student_name, username, company_name, supervisor_score, teacher_score, final_grade, status, remarks) VALUES (?, ?, ?, ?, 0, ?, ?, ?)");
                    $insEval->execute([$evalStudentName, $evalStudentUser, $hostCompany, $totalScore, $calculatedFinal, $evalStatus, $comments ?: ($feedbackOverall ?: 'Supervisor evaluation submitted.')]);
                }
            } catch (Throwable $e) {}

            if ($student) {
                createNotification(
                    $pdo,
                    $student['username'],
                    'student',
                    'evaluation_submitted',
                    'Supervisor Evaluation Submitted',
                    "Your supervisor has submitted an evaluation for {$schoolYear} {$semester}. Score: {$totalScore}% (60% weighted: {$rating60pct}).",
                    $evalId
                );
            }

            $tchStmt = $pdo->prepare("
                SELECT DISTINCT u.username, u.full_name
                  FROM users u
                 WHERE u.role = 'teacher'
                   AND u.id IN (
                       SELECT teacher_id FROM student_profiles WHERE user_id = ?
                   )
                 LIMIT 5
            ");
            $tchStmt->execute([$studentId]);
            $teachers = $tchStmt->fetchAll();
            foreach ($teachers as $tch) {
                createNotification(
                    $pdo,
                    $tch['username'],
                    'teacher',
                    'evaluation_submitted',
                    'Supervisor Evaluation Submitted',
                    "Supervisor evaluation submitted for student #{$studentId} ({$schoolYear} {$semester}). Supervisor score: {$totalScore}/10.",
                    $evalId
                );
            }
        }

        logAudit(
            $pdo,
            $actor['username'],
            $actor['id'] ?? null,
            $auditAction,
            'supervisor_evaluation',
            $evalId,
            'success',
            "Student #{$studentId} | Score: {$totalScore} | 60%: {$rating60pct} | Status: {$status}"
        );

        $fetch = $pdo->prepare('SELECT * FROM supervisor_evaluations WHERE id = ?');
        $fetch->execute([$evalId]);
        jsonSuccess(mapSupervisorEvalRow($fetch->fetch()));
    }

    jsonError('Method not allowed.', 405);

} catch (PDOException $e) {
    handleDatabaseException($e, 'Supervisor evaluation operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
