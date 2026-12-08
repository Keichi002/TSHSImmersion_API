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
    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = requireAuth(['teacher', 'admin']);
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    if ($method !== 'GET') {
        jsonError('Method not allowed.', 405);
    }

    if (isset($_GET['monitors']) || (isset($_GET['action']) && $_GET['action'] === 'monitors')) {
        $mStmt = $pdo->query("SELECT id, full_name, username, email, contact_number, role, sub_role, section_assignment FROM users WHERE (role IN ('teacher', 'monitor', 'adviser') OR sub_role = 'monitor') AND status = 'active' ORDER BY full_name ASC");
        jsonSuccess($mStmt->fetchAll(PDO::FETCH_ASSOC));
    }

    $teacherUsername = trim($_GET['teacher_username'] ?? '');
    if (in_array($actorRole, ['teacher', 'adviser', 'monitor'], true)) {
        $teacherUsername = $sessionUser['username'] ?? $teacherUsername;
    }
    $callerCtx = ($teacherUsername !== '')
        ? resolveTeacherMonitorContext($pdo, (int)($sessionUser['id'] ?? 0), $teacherUsername, $sessionUser)
        : ['isMonitor' => false];

    $schoolYear = trim($_GET['school_year'] ?? '2026-2027');
    $semester = trim($_GET['semester'] ?? '1st Semester');
    $todayDate = date('Y-m-d');

    $stWhere = "sp.status = 'active'";
    $stParams = [];
    if (!empty($schoolYear)) {
        $stWhere .= " AND (sp.school_year = ? OR sp.school_year IS NULL)";
        $stParams[] = $schoolYear;
    }
    if (!empty($teacherUsername)) {
        if (!empty($callerCtx['isMonitor'])) {
            [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $callerCtx, $pdo);
            $stWhere .= " AND {$monSql}";
            $stParams = array_merge($stParams, $monParams);
        } else {
            [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $callerCtx, $pdo);
            [$advMonSql, $advMonParams] = buildMonitoringTabAdviserFilterSql('sp', $callerCtx, $pdo);
            $stWhere .= " AND ((LOWER(TRIM(COALESCE(sp.teacher_username, ''))) = LOWER(TRIM(?)) AND {$advMonSql}) OR ({$monSql}))";
            $stParams = array_merge($stParams, [$teacherUsername], $advMonParams, $monParams);
        }
    }

    $totStmt = $pdo->prepare("SELECT COUNT(*) FROM student_profiles sp WHERE {$stWhere}");
    $totStmt->execute($stParams);
    $totalStudents = (int)$totStmt->fetchColumn();

    $strandStmt = $pdo->prepare("
        SELECT COALESCE(sp.track, sp.strand, 'Unspecified') as strand, COUNT(*) as count
        FROM student_profiles sp
        WHERE {$stWhere}
        GROUP BY strand
        ORDER BY count DESC
    ");
    $strandStmt->execute($stParams);
    $byStrand = $strandStmt->fetchAll(PDO::FETCH_ASSOC);

    $secStmt = $pdo->prepare("
        SELECT COALESCE(sp.section, 'Unassigned') as section, COUNT(*) as count
        FROM student_profiles sp
        WHERE {$stWhere}
        GROUP BY section
        ORDER BY section ASC
    ");
    $secStmt->execute($stParams);
    $bySection = $secStmt->fetchAll(PDO::FETCH_ASSOC);

    $indStmt = $pdo->prepare("
        SELECT COALESCE(sp.company_assignment, 'Unassigned') as company_name, COUNT(*) as count
        FROM student_profiles sp
        WHERE {$stWhere}
        GROUP BY company_name
        ORDER BY count DESC
    ");
    $indStmt->execute($stParams);
    $byIndustry = $indStmt->fetchAll(PDO::FETCH_ASSOC);

    $attStmt = $pdo->prepare("
        SELECT 
            SUM(CASE WHEN d.status IN ('Present', 'present') THEN 1 ELSE 0 END) as present_count,
            SUM(CASE WHEN d.status IN ('Late', 'late') THEN 1 ELSE 0 END) as late_count,
            SUM(CASE WHEN d.status IN ('Absent', 'absent') THEN 1 ELSE 0 END) as absent_count
        FROM dtr_records d
        JOIN student_profiles sp ON (sp.full_name = d.student_name OR (SELECT username FROM users WHERE id = sp.user_id) = d.username)
        WHERE {$stWhere} AND d.shift_date = ?
    ");
    $attParams = array_merge($stParams, [$todayDate]);
    $attStmt->execute($attParams);
    $todayAtt = $attStmt->fetch(PDO::FETCH_ASSOC) ?: ['present_count' => 0, 'late_count' => 0, 'absent_count' => 0];

    $todayPresent = (int)($todayAtt['present_count'] ?? 0);
    $todayLate = (int)($todayAtt['late_count'] ?? 0);
    $todayAbsent = (int)($todayAtt['absent_count'] ?? 0);
    $notTimedIn = max(0, $totalStudents - ($todayPresent + $todayLate + $todayAbsent));

    $docStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM files f
        JOIN student_profiles sp ON (sp.id = f.student_id OR (SELECT username FROM users WHERE id = sp.user_id) = f.user_id)
        WHERE {$stWhere} AND f.status = 'pending'
    ");
    $docStmt->execute($stParams);
    $pendingDocs = (int)$docStmt->fetchColumn();

    $evalStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM student_profiles sp
        LEFT JOIN final_grades fg ON fg.student_id = sp.id AND fg.school_year = sp.school_year
        WHERE {$stWhere} AND (fg.final_grade IS NULL OR fg.final_grade = 0)
    ");
    $evalStmt->execute($stParams);
    $pendingEvaluations = (int)$evalStmt->fetchColumn();

    $teachStmt = $pdo->query("
        SELECT u.id, u.full_name as teacher_name, u.username as teacher_username, u.sub_role,
               COUNT(DISTINCT sp.id) as student_count
        FROM users u
        LEFT JOIN student_profiles sp ON (
            (LOWER(TRIM(COALESCE(sp.monitor_username, ''))) = LOWER(TRIM(u.username)) OR (sp.monitor_id IS NOT NULL AND sp.monitor_id = u.id))
            OR (
                LOWER(TRIM(COALESCE(sp.teacher_username, ''))) = LOWER(TRIM(u.username))
                AND (sp.monitor_id IS NULL OR sp.monitor_id = 0)
                AND TRIM(COALESCE(sp.monitor_username, '')) = ''
                AND TRIM(COALESCE(sp.monitor_name, '')) = ''
            )
        ) AND sp.status = 'active'
        WHERE (u.role IN ('teacher', 'monitor', 'adviser') OR u.sub_role = 'monitor')
        GROUP BY u.id
        ORDER BY u.full_name ASC
    ");
    $byTeacher = $teachStmt->fetchAll(PDO::FETCH_ASSOC);

    jsonSuccess([
        'totalStudents' => $totalStudents,
        'todayAttendance' => [
            'present' => $todayPresent,
            'late' => $todayLate,
            'absent' => $todayAbsent,
            'notTimedIn' => $notTimedIn
        ],
        'pendingDocuments' => $pendingDocs,
        'pendingEvaluations' => $pendingEvaluations,
        'byStrand' => $byStrand,
        'bySection' => $bySection,
        'byIndustry' => $byIndustry,
        'byTeacher' => $byTeacher,
        'schoolYear' => $schoolYear,
        'todayDate' => $todayDate
    ]);

} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
