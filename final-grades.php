<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function mapFinalGradeRow(array $row): array
{
    return [
        'id'                  => (int)   $row['id'],
        'studentId'           => (int)   $row['student_id'],
        'studentName'         =>         $row['student_name']         ?? null,
        'lrn'                 =>         $row['lrn']                  ?? null,
        'strand'              =>         $row['strand']               ?? null,
        'section'             =>         $row['section']              ?? null,
        'company'             =>         $row['company']              ?? null,
        'schoolYear'          =>         $row['school_year'],
        'semester'            =>         $row['semester'],
        'supervisorScore'     => (float) ($row['supervisor_score']    ?? 0),
        'supervisorWeighted'  => (float) ($row['supervisor_weighted'] ?? 0),
        'teacherScore'        => (float) ($row['teacher_score']       ?? 0),
        'teacherWeighted'     => (float) ($row['teacher_weighted']    ?? 0),
        'finalGrade'          => (float) ($row['final_grade']         ?? 0),
        'isFinalized'         => !empty($row['is_finalized']) || (!empty($row['supervisor_weighted']) && !empty($row['teacher_weighted']) && (float)$row['supervisor_weighted'] > 0 && (float)$row['teacher_weighted'] > 0),
        'status'              => (!empty($row['is_finalized']) || (!empty($row['supervisor_weighted']) && !empty($row['teacher_weighted']) && (float)$row['supervisor_weighted'] > 0 && (float)$row['teacher_weighted'] > 0)) ? 'Finalized' : 'Pending',
        'remarks'             =>         $row['remarks']              ?? null,
        'computedAt'          =>         $row['computed_at']          ?? null,
        'updatedAt'           =>         $row['updated_at']           ?? null,
    ];
}

try {
    $pdo    = getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    $user = requireAuth(['admin', 'teacher', 'supervisor', 'student']);
    $role     = strtolower($user['role'] ?? 'guest');
    $actorId  = (int) ($user['id'] ?? 0);
    $username = $user['username'] ?? '';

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

        $isOwnView = ($role === 'student') || (isset($_GET['me']) && $_GET['me'] == '1');
        if ($isOwnView) {
            
            $spStmt = $pdo->prepare('SELECT id, full_name, track, section, company_assignment, lrn FROM student_profiles WHERE user_id = ? LIMIT 1');
            $spStmt->execute([$actorId]);
            $sp = $spStmt->fetch();

            $studentId = $sp ? (int) $sp['id'] : (isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0);

            if ($studentId <= 0) {
                jsonError('Student profile not found.', 404);
            }

            $schoolYear = trim($_GET['school_year'] ?? '');
            $semester   = trim($_GET['semester']    ?? '');

            $conditions = ['fg.student_id = ?'];
            $params     = [$studentId];
            if ($schoolYear !== '') { $conditions[] = 'fg.school_year = ?'; $params[] = $schoolYear; }
            if ($semester   !== '') { $conditions[] = 'fg.semester    = ?'; $params[] = $semester;   }

            $where = implode(' AND ', $conditions);
            $stmt  = $pdo->prepare("
                SELECT fg.*,
                       COALESCE(sp.full_name, u.full_name) AS student_name,
                       sp.lrn                              AS lrn,
                       sp.track                            AS strand,
                       sp.section                          AS section,
                       sp.company_assignment               AS company
                  FROM final_grades fg
                  LEFT JOIN student_profiles sp ON sp.id = fg.student_id
                  LEFT JOIN users u             ON u.id  = sp.user_id
                 WHERE {$where}
                 ORDER BY fg.school_year DESC, fg.semester DESC
            ");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            jsonSuccess(array_map('mapFinalGradeRow', $rows));
        }

        $conditions = [];
        $params     = [];

        $studentId = isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0;
        if ($studentId > 0) {
            $conditions[] = 'fg.student_id = ?';
            $params[]     = $studentId;
        }

        $schoolYear = trim($_GET['school_year'] ?? '');
        if ($schoolYear !== '') {
            $conditions[] = 'fg.school_year = ?';
            $params[]     = $schoolYear;
        }

        $semester = trim($_GET['semester'] ?? '');
        if ($semester !== '') {
            $conditions[] = 'fg.semester = ?';
            $params[]     = $semester;
        }

        $section = trim($_GET['section'] ?? '');
        if ($section !== '') {
            $conditions[] = 'sp.section = ?';
            $params[]     = $section;
        }

        $strand = trim($_GET['strand'] ?? '');
        if ($strand !== '') {
            $conditions[] = 'sp.track LIKE ?';
            $params[]     = '%' . $strand . '%';
        }

        
        $adviserUsername = trim($_GET['adviser_username'] ?? '');
        if ($adviserUsername !== '') {
            $conditions[] = "(
                sp.teacher_username = ?
                OR sp.section IN (
                    SELECT DISTINCT section
                      FROM student_profiles sp2
                     WHERE sp2.teacher_username = ?
                )
            )";
            $params[] = $adviserUsername;
            $params[] = $adviserUsername;
        }

        if (in_array($role, ['teacher', 'adviser', 'monitor', 'teacher_monitor', 'teacher_adviser'], true) && $studentId <= 0 && $adviserUsername === '') {
            $tCtx = resolveTeacherMonitorContext($pdo, (int)$actorId, $username, $sessionUser);
            if ($tCtx['isMonitor']) {
                [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $tCtx);
                $conditions[] = $monSql;
                $params = array_merge($params, $monParams);
            } else {
                $conditions[] = "(sp.teacher_username = ? OR sp.teacher_id = ? OR sp.monitor_username = ? OR sp.monitor_id = ?)";
                $params[]     = $username;
                $params[]     = $actorId;
                $params[]     = $username;
                $params[]     = $actorId;
            }
        }

        if ($role === 'supervisor') {
            $conditions[] = "(
                u.company_assignment IN (
                    SELECT company_name FROM partners
                     WHERE id IN (
                         SELECT partner_id FROM partner_supervisors WHERE supervisor_user_id = ?
                     )
                     OR company_name = (SELECT company_assignment FROM users WHERE id = ?)
                )
                OR sp.company_assignment = (SELECT company_assignment FROM users WHERE id = ?)
                OR sp.id IN (SELECT student_id FROM student_assignments WHERE supervisor_id = ? OR supervisor_username = ?)
            )";
            $params[] = $actorId;
            $params[] = $actorId;
            $params[] = $actorId;
            $params[] = $actorId;
            $params[] = $username;
        }

        $whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $stmt = $pdo->prepare("
            SELECT fg.*,
                   COALESCE(sp.full_name, u.full_name)    AS student_name,
                   sp.lrn                                  AS lrn,
                   sp.track                                AS strand,
                   sp.section                              AS section,
                   COALESCE(sp.company_assignment, u.company_assignment) AS company
              FROM final_grades fg
              LEFT JOIN student_profiles sp ON sp.id  = fg.student_id
              LEFT JOIN users u             ON u.id   = sp.user_id
             {$whereClause}
             ORDER BY sp.section ASC, student_name ASC, fg.school_year DESC, fg.semester DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        jsonSuccess(array_map('mapFinalGradeRow', $rows));
    }

    if ($method === 'POST') {
        if ($role !== 'admin') {
            jsonError('Only administrators may manually set final grades.', 403);
        }

        $input = getJsonInput();

        $studentId          = (int)   ($input['student_id']          ?? 0);
        $schoolYear         = trim(    $input['school_year']          ?? '2026-2027');
        $semester           = trim(    $input['semester']             ?? '1st Semester');
        $supervisorScore    = (float) ($input['supervisor_score']     ?? 0);
        $supervisorWeighted = (float) ($input['supervisor_weighted']  ?? ($supervisorScore * 0.60));
        $teacherScore       = (float) ($input['teacher_score']        ?? 0);
        $teacherWeighted    = (float) ($input['teacher_weighted']     ?? ($teacherScore * 0.40));
        $finalGrade         = isset($input['final_grade'])
                              ? (float) $input['final_grade']
                              : round($supervisorWeighted + $teacherWeighted, 2);
        $remarks            = trim($input['remarks'] ?? '');

        if ($studentId <= 0) {
            jsonError('student_id is required.');
        }

        $stuChk = $pdo->prepare('SELECT id FROM student_profiles WHERE id = ?');
        $stuChk->execute([$studentId]);
        if (!$stuChk->fetch()) {
            jsonError('Student profile not found.', 404);
        }

        $upsert = $pdo->prepare("
            INSERT INTO final_grades
                (student_id, school_year, semester, supervisor_score, supervisor_weighted,
                 teacher_score, teacher_weighted, final_grade, remarks, computed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                supervisor_score    = VALUES(supervisor_score),
                supervisor_weighted = VALUES(supervisor_weighted),
                teacher_score       = VALUES(teacher_score),
                teacher_weighted    = VALUES(teacher_weighted),
                final_grade         = VALUES(final_grade),
                remarks             = VALUES(remarks),
                updated_at          = NOW()
        ");
        $upsert->execute([
            $studentId,
            $schoolYear,
            $semester,
            $supervisorScore,
            $supervisorWeighted,
            $teacherScore,
            $teacherWeighted,
            $finalGrade,
            $remarks !== '' ? $remarks : null,
        ]);

        $fetch = $pdo->prepare("
            SELECT fg.*,
                   COALESCE(sp.full_name, u.full_name)    AS student_name,
                   sp.lrn                                  AS lrn,
                   sp.track                                AS strand,
                   sp.section                              AS section,
                   COALESCE(sp.company_assignment, u.company_assignment) AS company
              FROM final_grades fg
              LEFT JOIN student_profiles sp ON sp.id  = fg.student_id
              LEFT JOIN users u             ON u.id   = sp.user_id
             WHERE fg.student_id = ? AND fg.school_year = ? AND fg.semester = ?
             LIMIT 1
        ");
        $fetch->execute([$studentId, $schoolYear, $semester]);
        $saved = $fetch->fetch();

        logAudit(
            $pdo,
            $username,
            $actorId ?: null,
            'Manual Final Grade Adjustment',
            'final_grade',
            $saved ? (int) $saved['id'] : null,
            'success',
            "Student #{$studentId} | {$schoolYear} {$semester} | Final: {$finalGrade}"
        );

        $stuStmt = $pdo->prepare("SELECT u.username FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.id = ? LIMIT 1");
        $stuStmt->execute([$studentId]);
        $stuUsername = $stuStmt->fetchColumn();
        if ($stuUsername) {
            createNotification(
                $pdo,
                $stuUsername,
                'student',
                'grade_updated',
                'Final Grade Updated',
                "Your final grade for {$schoolYear} {$semester} has been updated to {$finalGrade}.",
                $saved ? (int) $saved['id'] : null
            );
        }

        jsonSuccess($saved ? mapFinalGradeRow($saved) : ['finalGrade' => $finalGrade]);
    }

    jsonError('Method not allowed.', 405);

} catch (PDOException $e) {
    handleDatabaseException($e, 'Final grades operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
