<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = getConnection();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS accomplishment_journals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_name VARCHAR(255) NOT NULL,
            username VARCHAR(50) NOT NULL,
            company_name VARCHAR(255) NULL,
            journal_date DATE NOT NULL,
            time_in VARCHAR(20) NULL,
            time_out VARCHAR(20) NULL,
            hours_rendered DECIMAL(5,2) DEFAULT 0.00,
            tasks_completed TEXT NOT NULL,
            skills_applied TEXT NULL,
            problems_encountered TEXT NULL,
            solutions_applied TEXT NULL,
            reflection TEXT NULL,
            photo_attachments TEXT NULL,
            captions TEXT NULL,
            supervisor_remarks TEXT NULL,
            teacher_remarks TEXT NULL,
            status ENUM('pending','submitted','approved','returned') DEFAULT 'submitted',
            school_year VARCHAR(20) DEFAULT '2026-2027',
            semester VARCHAR(20) DEFAULT '1st Semester',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_username (username),
            INDEX idx_journal_date (journal_date),
            INDEX idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    try { $pdo->exec("ALTER TABLE accomplishment_journals ADD COLUMN school_year VARCHAR(20) DEFAULT '2026-2027'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE accomplishment_journals ADD COLUMN semester VARCHAR(20) DEFAULT '1st Semester'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE accomplishment_journals ADD COLUMN captions TEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE accomplishment_journals ADD COLUMN day_number INT NULL"); } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    
    
    if ($method === 'GET') {

        $reportType = trim($_GET['type'] ?? '');

        
        
        if ($reportType !== '') {
            $sessionUser = requireAuth(['admin', 'teacher', 'supervisor']);
            $callerRole  = strtolower($sessionUser['role'] ?? 'guest');
            $callerUser  = trim((string)($sessionUser['username'] ?? ''));
            $callerId    = (int)($sessionUser['id'] ?? 0);
            $adviserSection = trim((string)($sessionUser['section_assignment'] ?? ''));
            $adviserTrack   = trim((string)($sessionUser['track'] ?? ''));

            $isTeacherScope = in_array($callerRole, ['teacher', 'adviser', 'monitor', 'coordinator', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor'], true);
            $callerMonitorCtx = $isTeacherScope ? resolveTeacherMonitorContext($pdo, $callerId, $callerUser, $sessionUser) : ['isMonitor' => false, 'section' => '', 'track' => ''];
            if ($isTeacherScope) {
                if ($callerId <= 0 && $callerMonitorCtx['id'] > 0) $callerId = $callerMonitorCtx['id'];
                if ($adviserSection === '') $adviserSection = $callerMonitorCtx['section'];
                if ($adviserTrack === '') $adviserTrack = $callerMonitorCtx['track'];
            }

            $schoolYear = trim($_GET['school_year'] ?? ($_GET['schoolYear'] ?? ''));
            $semester   = trim($_GET['semester'] ?? '');
            $strand     = trim($_GET['strand'] ?? '');
            $section    = trim($_GET['section'] ?? '');
            $teacherUser = trim($_GET['teacher_username'] ?? ($_GET['teacher'] ?? ''));
            $companyName = trim($_GET['company'] ?? ($_GET['company_name'] ?? ''));

            $applyTeacherScope = static function (string &$q, array &$params, string $spAlias = 'sp') use ($pdo, $isTeacherScope, $callerUser, $callerId, $adviserSection, $adviserTrack, $callerMonitorCtx): void {
                if (!$isTeacherScope || ($callerUser === '' && $callerId <= 0)) return;
                if (!empty($callerMonitorCtx['isMonitor'])) {
                    [$monSql, $monParams] = buildStudentMonitorScopeSql($spAlias, $callerMonitorCtx, $pdo);
                    $q .= " AND {$monSql}";
                    foreach ($monParams as $mp) $params[] = $mp;
                    return;
                }
                [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql($spAlias, $callerMonitorCtx, $pdo);
                if ($adviserSection !== '') {
                    $q .= " AND ({$spAlias}.teacher_username = ? OR ({$monFallbackSql}) OR (? > 0 AND {$spAlias}.teacher_id = ?) OR (LOWER(TRIM({$spAlias}.section)) = LOWER(TRIM(?)) AND (? = '' OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM({$spAlias}.strand), ''), TRIM({$spAlias}.track), '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')) OR LOWER(REPLACE(TRIM(COALESCE({$spAlias}.track, '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')))))";
                    $params[] = $callerUser;
                    foreach ($monFallbackParams as $mp) $params[] = $mp;
                    $params[] = $callerId;
                    $params[] = $callerId;
                    $params[] = $adviserSection;
                    $params[] = $adviserTrack;
                    $params[] = $adviserTrack;
                    $params[] = $adviserTrack;
                } else {
                    $q .= " AND ({$spAlias}.teacher_username = ? OR ({$monFallbackSql}) OR (? > 0 AND {$spAlias}.teacher_id = ?))";
                    $params[] = $callerUser;
                    foreach ($monFallbackParams as $mp) $params[] = $mp;
                    $params[] = $callerId;
                    $params[] = $callerId;
                }
            };

            switch ($reportType) {

                
                
                case 'student_assignment': {
                    $q = '
                        SELECT sp.id, sp.full_name, sp.lrn, sp.track, sp.strand, sp.section, sp.school_year, sp.semester,
                               sp.company_assignment, sp.teacher_name, sp.teacher_username,
                               sp.monitor_name, sp.monitor_username, sp.job_title,
                               sa.partner_name, sa.coordinator_name, sa.status AS assignment_status, sa.assigned_date,
                               u_t.full_name AS teacher_full_name,
                               p.contact_person AS supervisor_name, p.contact_number AS supervisor_phone
                        FROM student_profiles sp
                        LEFT JOIN student_assignments sa ON sa.student_id = sp.id
                        LEFT JOIN users u_t ON u_t.username = sp.teacher_username
                        LEFT JOIN partners p ON sa.partner_id = p.id
                        WHERE sp.status = \'active\'
                    ';
                    $params = [];
                    if ($schoolYear) { $q .= ' AND sp.school_year = ?'; $params[] = $schoolYear; }
                    if ($semester)   { $q .= ' AND sp.semester = ?'; $params[] = $semester; }
                    if ($strand)     { $q .= ' AND (sp.track = ? OR sp.strand = ?)'; $params[] = $strand; $params[] = $strand; }
                    if ($section)    { $q .= ' AND sp.section = ?'; $params[] = $section; }
                    if ($isTeacherScope) {
                        $applyTeacherScope($q, $params, 'sp');
                    } elseif ($teacherUser) {
                        $q .= ' AND (sp.teacher_username = ? OR sp.monitor_username = ?)'; $params[] = $teacherUser; $params[] = $teacherUser;
                    }
                    if ($companyName){ $q .= ' AND (sp.company_assignment LIKE ? OR sa.partner_name LIKE ?)'; $params[] = "%{$companyName}%"; $params[] = "%{$companyName}%"; }
                    $q .= ' GROUP BY sp.id ORDER BY sp.full_name ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'student_assignment', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'industry': {
                    $q = '
                        SELECT p.id, p.company_name, p.industry_type, p.industry_sector, p.address,
                               p.slots_available, p.moa_status, p.is_active, p.contact_person, p.contact_number,
                               COUNT(DISTINCT sp.id) AS student_count,
                               GROUP_CONCAT(DISTINCT sp.full_name ORDER BY sp.full_name SEPARATOR \', \') AS students
                        FROM partners p
                        LEFT JOIN student_profiles sp ON sp.company_assignment = p.company_name AND sp.status = \'active\'
                        WHERE 1=1
                    ';
                    $params = [];
                    if ($schoolYear) {
                        $q .= ' AND (sp.school_year = ? OR sp.school_year IS NULL)';
                        $params[] = $schoolYear;
                    }
                    $q .= ' GROUP BY p.id ORDER BY p.company_name ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'industry', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'teacher_monitoring': {
                    $q = '
                        SELECT u.id AS teacher_id, u.full_name AS teacher_name, u.username AS teacher_username,
                               u.role, u.sub_role,
                               COUNT(DISTINCT sp.id) AS student_count,
                               GROUP_CONCAT(DISTINCT CONCAT(sp.full_name, \' (\', COALESCE(sp.section, \'\'), \')\') ORDER BY sp.full_name SEPARATOR \' | \') AS students_list,
                               GROUP_CONCAT(DISTINCT sp.section ORDER BY sp.section SEPARATOR \', \') AS sections,
                               GROUP_CONCAT(DISTINCT COALESCE(sp.track, sp.strand) ORDER BY sp.track SEPARATOR \', \') AS strands
                        FROM users u
                        LEFT JOIN student_profiles sp ON (
                            (LOWER(TRIM(COALESCE(sp.monitor_username, \'\'))) = LOWER(TRIM(u.username)) OR (sp.monitor_id IS NOT NULL AND sp.monitor_id = u.id))
                            OR (
                                LOWER(TRIM(COALESCE(sp.teacher_username, \'\'))) = LOWER(TRIM(u.username))
                                AND (sp.monitor_id IS NULL OR sp.monitor_id = 0)
                                AND TRIM(COALESCE(sp.monitor_username, \'\')) = \'\'
                                AND TRIM(COALESCE(sp.monitor_name, \'\')) = \'\'
                            )
                        ) AND sp.status = \'active\'
                        WHERE (u.role IN (\'teacher\', \'monitor\', \'adviser\') OR u.sub_role = \'monitor\')
                    ';
                    $params = [];
                    if ($teacherUser) { $q .= ' AND u.username = ?'; $params[] = $teacherUser; }
                    if ($schoolYear)  { $q .= ' AND (sp.school_year = ? OR sp.school_year IS NULL)'; $params[] = $schoolYear; }
                    $q .= ' GROUP BY u.id ORDER BY u.full_name ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'teacher_monitoring', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'strand': {
                    $q = '
                        SELECT COALESCE(sp.track, sp.strand, \'Unknown\') AS strand,
                               COUNT(DISTINCT sp.id) AS student_count,
                               GROUP_CONCAT(DISTINCT sp.section ORDER BY sp.section SEPARATOR \', \') AS sections
                        FROM student_profiles sp
                        WHERE sp.status = \'active\'
                    ';
                    $params = [];
                    if ($schoolYear) { $q .= ' AND sp.school_year = ?'; $params[] = $schoolYear; }
                    if ($semester)   { $q .= ' AND sp.semester = ?'; $params[] = $semester; }
                    $q .= ' GROUP BY strand ORDER BY strand ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'strand', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'section': {
                    $q = '
                        SELECT sp.section, COALESCE(sp.track, sp.strand) AS strand,
                               sp.school_year, sp.semester,
                               COUNT(DISTINCT sp.id) AS student_count,
                               SUM(CASE WHEN d.status IN (\'Present\',\'present\') THEN 1 ELSE 0 END) AS total_present,
                               SUM(CASE WHEN d.status IN (\'Late\',\'late\') THEN 1 ELSE 0 END) AS total_late,
                               SUM(CASE WHEN d.status IN (\'Absent\',\'absent\') THEN 1 ELSE 0 END) AS total_absent,
                               ROUND(COALESCE(SUM(CASE WHEN LOWER(COALESCE(d.status, \'\')) != \'absent\' THEN d.hours_rendered ELSE 0 END), 0), 2) AS total_hours_rendered,
                               ROUND(COALESCE(SUM(CASE WHEN LOWER(COALESCE(d.status, \'\')) != \'absent\' THEN d.hours_rendered ELSE 0 END), 0) / GREATEST(1, COUNT(DISTINCT sp.id)), 2) AS avg_hours_rendered,
                               AVG(fg.final_grade) AS avg_final_grade
                        FROM student_profiles sp
                        LEFT JOIN users u2 ON u2.id = sp.user_id
                        LEFT JOIN dtr_records d ON (
                            (d.student_id IS NOT NULL AND d.student_id > 0 AND (d.student_id = sp.id OR d.student_id = sp.user_id))
                            OR (u2.username IS NOT NULL AND u2.username != \'\' AND LOWER(TRIM(d.username)) = LOWER(TRIM(u2.username)))
                            OR (sp.email IS NOT NULL AND sp.email != \'\' AND LOWER(TRIM(d.username)) = LOWER(TRIM(sp.email)))
                            OR (sp.full_name IS NOT NULL AND sp.full_name != \'\' AND LOWER(TRIM(d.student_name)) = LOWER(TRIM(sp.full_name)))
                        )
                        LEFT JOIN final_grades fg ON fg.student_id = sp.id AND fg.school_year = sp.school_year
                        WHERE sp.status = \'active\'
                    ';
                    $params = [];
                    if ($schoolYear) { $q .= ' AND sp.school_year = ?'; $params[] = $schoolYear; }
                    if ($semester)   { $q .= ' AND sp.semester = ?'; $params[] = $semester; }
                    if ($strand)     { $q .= ' AND (sp.track = ? OR sp.strand = ?)'; $params[] = $strand; $params[] = $strand; }
                    if ($section)    { $q .= ' AND sp.section = ?'; $params[] = $section; }
                    $q .= ' GROUP BY sp.section, strand, sp.school_year, sp.semester ORDER BY strand ASC, sp.section ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'section', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'attendance': {
                    ensureDtrEarlyLeaveColumns($pdo);
                    $q = '
                        SELECT d.id, d.student_id, d.student_name, d.username, d.company_name, d.lrn,
                               COALESCE(NULLIF(d.section, ""), MAX(sp.section)) AS section,
                               d.shift_date, d.time_in, d.time_out, d.total_duration, d.hours_rendered, d.status,
                               d.teacher_status, d.supervisor_status,
                               d.early_leave, d.early_leave_reason,
                               d.location_in, d.location_out, d.lat_in, d.lng_in,
                               d.late_reason, d.absence_reason, d.remarks,
                               d.verification_method, d.school_year, d.semester
                        FROM dtr_records d
                        LEFT JOIN users u_d ON (d.username IS NOT NULL AND d.username != "" AND LOWER(TRIM(u_d.username)) = LOWER(TRIM(d.username)))
                        LEFT JOIN student_profiles sp ON (
                            (d.student_id IS NOT NULL AND d.student_id > 0 AND (sp.user_id = d.student_id OR sp.id = d.student_id))
                            OR (u_d.id IS NOT NULL AND sp.user_id = u_d.id)
                            OR (d.lrn IS NOT NULL AND d.lrn != "" AND sp.lrn = d.lrn)
                            OR (d.student_name IS NOT NULL AND d.student_name != "" AND LOWER(TRIM(sp.full_name)) = LOWER(TRIM(d.student_name)))
                        )
                        WHERE 1=1
                    ';
                    $params = [];
                    if ($schoolYear) { $q .= ' AND d.school_year = ?'; $params[] = $schoolYear; }
                    if ($semester)   { $q .= ' AND d.semester = ?'; $params[] = $semester; }
                    if ($section)    { $q .= ' AND COALESCE(NULLIF(d.section, ""), sp.section) = ?'; $params[] = $section; }
                    if ($companyName){ $q .= ' AND d.company_name LIKE ?'; $params[] = "%{$companyName}%"; }
                    if ($isTeacherScope && ($callerUser !== '' || $callerId > 0)) {
                        if (!empty($callerMonitorCtx['isMonitor'])) {
                            [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $callerMonitorCtx, $pdo);
                            $q .= " AND {$monSql}";
                            foreach ($monParams as $mp) $params[] = $mp;
                        } else {
                            [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql('sp', $callerMonitorCtx, $pdo);
                            if ($adviserSection !== '') {
                                $q .= " AND (LOWER(TRIM(COALESCE(d.teacher_username, \"\"))) = LOWER(TRIM(?)) OR (? > 0 AND d.teacher_id = ?) OR LOWER(TRIM(COALESCE(sp.teacher_username, \"\"))) = LOWER(TRIM(?)) OR ({$monFallbackSql}) OR (? > 0 AND sp.teacher_id = ?) OR (LOWER(TRIM(COALESCE(NULLIF(d.section, \"\"), sp.section))) = LOWER(TRIM(?)) AND (? = \"\" OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(sp.strand), \"\"), TRIM(sp.track), \"\")), \" \", \"\")) = LOWER(REPLACE(TRIM(?), \" \", \"\")) OR LOWER(REPLACE(TRIM(COALESCE(sp.track, \"\")), \" \", \"\")) = LOWER(REPLACE(TRIM(?), \" \", \"\")))))";
                                $params[] = $callerUser; $params[] = $callerId; $params[] = $callerId; $params[] = $callerUser;
                                foreach ($monFallbackParams as $mp) $params[] = $mp;
                                $params[] = $callerId; $params[] = $callerId; $params[] = $adviserSection; $params[] = $adviserTrack; $params[] = $adviserTrack; $params[] = $adviserTrack;
                            } else {
                                $q .= " AND (LOWER(TRIM(COALESCE(d.teacher_username, \"\"))) = LOWER(TRIM(?)) OR (? > 0 AND d.teacher_id = ?) OR LOWER(TRIM(COALESCE(sp.teacher_username, \"\"))) = LOWER(TRIM(?)) OR ({$monFallbackSql}) OR (? > 0 AND sp.teacher_id = ?))";
                                $params[] = $callerUser; $params[] = $callerId; $params[] = $callerId; $params[] = $callerUser;
                                foreach ($monFallbackParams as $mp) $params[] = $mp;
                                $params[] = $callerId; $params[] = $callerId;
                            }
                        }
                    } elseif ($teacherUser) {
                        $q .= ' AND LOWER(TRIM(COALESCE(d.teacher_username, ""))) = LOWER(TRIM(?))'; $params[] = $teacherUser;
                    }
                    
                    $sessionUser2 = getCurrentUserSession();
                    if ($sessionUser2 && strtolower($sessionUser2['role'] ?? '') === 'student' && !$isTeacherScope && $callerRole === 'student') {
                        $q .= ' AND d.username = ?'; $params[] = $sessionUser2['username'];
                    }
                    if (!empty($_GET['username'])) { $q .= ' AND d.username = ?'; $params[] = trim($_GET['username']); }
                    $q .= ' GROUP BY d.id ORDER BY d.shift_date DESC, d.created_at DESC LIMIT 500';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Exclude weekend auto-absent records and compute fallback rendered hours when stored value is 0
                    $rows = [];
                    $totalHoursSum = 0.0;
                    foreach ($rawRows as $r) {
                        $stLower = strtolower(trim((string)($r['status'] ?? '')));
                        if ($stLower === 'absent' && empty($r['time_in']) && !empty($r['shift_date'])) {
                            $dow = (int)date('N', strtotime($r['shift_date']));
                            if ($dow >= 6) continue;
                        }

                        $hrs = computeEffectiveDtrHours($r);
                        if (isVerifiedEarlyLeaveDtrRow($r)) {
                            $r['total_duration'] = '8h 0m';
                        }
                        $r['hours_rendered'] = number_format($hrs, 2, '.', '');
                        $r['hoursRendered'] = $hrs;
                        $totalHoursSum += $hrs;
                        $rows[] = $r;
                    }
                    jsonSuccess(['type' => 'attendance', 'count' => count($rows), 'totalHoursRendered' => round($totalHoursSum, 2), 'data' => $rows]);
                }

                
                
                case 'document_compliance': {
                    // Use the canonical 7 mandatory pre-immersion requirements matching student/teacher compliance UI
                    $docTypes = [
                        'Application Letter',
                        'Resume',
                        'Barangay Clearance',
                        'Police Clearance',
                        "Mayor's Clearance",
                        'Medical Certificate',
                        'Parent Consent'
                    ];

                    $normDocKey = static function (?string $raw): string {
                        $decoded = html_entity_decode((string)$raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        return preg_replace('/[^a-z0-9]/', '', strtolower($decoded)) ?? '';
                    };

                    $q = '
                        SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, COALESCE(sp.track, sp.strand) AS strand,
                               sp.section, sp.school_year, sp.company_assignment,
                               u.username AS portal_username
                        FROM student_profiles sp
                        LEFT JOIN users u ON u.id = sp.user_id
                        WHERE sp.status = \'active\'
                    ';
                    $params = [];
                    if ($schoolYear) { $q .= ' AND sp.school_year = ?'; $params[] = $schoolYear; }
                    if ($strand)     { $q .= ' AND (sp.track = ? OR sp.strand = ?)'; $params[] = $strand; $params[] = $strand; }
                    if ($section)    { $q .= ' AND sp.section = ?'; $params[] = $section; }
                    if ($isTeacherScope) {
                        $applyTeacherScope($q, $params, 'sp');
                    } elseif ($teacherUser) {
                        $q .= ' AND (sp.teacher_username = ? OR sp.monitor_username = ?)'; $params[] = $teacherUser; $params[] = $teacherUser;
                    }
                    $q .= ' GROUP BY sp.id ORDER BY sp.full_name ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    $result = [];
                    foreach ($students as $student) {
                        $spId = (int)$student['id'];
                        $uId = (int)($student['user_id'] ?? 0);
                        $pUser = trim((string)($student['portal_username'] ?? ''));
                        $sFullName = trim((string)($student['full_name'] ?? ''));

                        $fileClauses = ['student_id = ?'];
                        $fileParams  = [$spId];
                        if ($uId > 0) {
                            $fileClauses[] = 'student_id = ?';
                            $fileParams[]  = $uId;
                        }
                        if ($pUser !== '') {
                            $fileClauses[] = 'LOWER(TRIM(user_id)) = LOWER(TRIM(?))';
                            $fileParams[]  = $pUser;
                        }
                        if ($sFullName !== '') {
                            $fileClauses[] = 'LOWER(TRIM(student_name)) = LOWER(TRIM(?))';
                            $fileParams[]  = $sFullName;
                        }

                        $fStmt = $pdo->prepare('
                            SELECT id, document_name, category, file_name, status, version, uploaded_at
                            FROM files
                            WHERE ' . implode(' OR ', $fileClauses) . '
                            ORDER BY version DESC, id DESC
                        ');
                        $fStmt->execute($fileParams);
                        $files = $fStmt->fetchAll(PDO::FETCH_ASSOC);

                        $docs = [];
                        $allApproved = true;
                        $approvedCount = 0;
                        $pendingCount = 0;
                        $returnedCount = 0;
                        $missingCount = 0;

                        foreach ($docTypes as $docName) {
                            $dNorm = $normDocKey($docName);
                            $matchedStatus = 'missing';

                            foreach ($files as $f) {
                                $fNorm = $normDocKey($f['document_name'] ?? ($f['category'] ?? ''));
                                $isMatch = ($fNorm === $dNorm)
                                    || ($dNorm === 'mayorsclearance' && str_contains($fNorm, 'mayor'))
                                    || ($dNorm === 'parentconsent' && str_contains($fNorm, 'parent'));
                                if ($isMatch) {
                                    $rawStatus = strtolower(trim((string)($f['status'] ?? 'pending')));
                                    if ($rawStatus === '' || $rawStatus === 'uploaded') {
                                        $rawStatus = 'pending';
                                    }
                                    $matchedStatus = $rawStatus;
                                    break; // Latest version wins
                                }
                            }

                            if ($matchedStatus === 'approved') {
                                $approvedCount++;
                            } else {
                                $allApproved = false;
                                if ($matchedStatus === 'missing') {
                                    $missingCount++;
                                } elseif (in_array($matchedStatus, ['rejected', 'returned', 'deficient'], true)) {
                                    $returnedCount++;
                                } else {
                                    $pendingCount++;
                                }
                            }
                            $docs[] = ['name' => $docName, 'status' => $matchedStatus];
                        }

                        $result[] = [
                            'studentId'     => $student['id'],
                            'studentName'   => $student['full_name'],
                            'lrn'           => $student['lrn'],
                            'strand'        => $student['strand'],
                            'section'       => $student['section'],
                            'schoolYear'    => $student['school_year'],
                            'company'       => $student['company_assignment'],
                            'documents'     => $docs,
                            'allApproved'   => $allApproved,
                            'approvedCount' => $approvedCount,
                            'pendingCount'  => $pendingCount,
                            'returnedCount' => $returnedCount,
                            'missingCount'  => $missingCount
                        ];
                    }
                    jsonSuccess(['type' => 'document_compliance', 'requiredDocs' => $docTypes, 'count' => count($result), 'data' => $result]);
                }

                
                
                case 'evaluation_grade': {
                    $q = '
                        SELECT sp.id AS student_id, sp.full_name, sp.lrn,
                               COALESCE(sp.track, sp.strand) AS strand, sp.section,
                               sp.school_year, sp.semester, sp.company_assignment,
                               sp.teacher_name, sp.teacher_username,
                               se.total_score AS supervisor_score, se.rating_60pct, se.status AS sup_status,
                               te.total_score AS teacher_score, te.rating_40pct, te.status AS teach_status,
                               fg.final_grade, fg.remarks AS grade_remarks, fg.computed_at
                        FROM student_profiles sp
                        LEFT JOIN supervisor_evaluations se ON se.id = (
                            SELECT se2.id FROM supervisor_evaluations se2
                            WHERE se2.student_id = sp.id OR (sp.user_id IS NOT NULL AND sp.user_id > 0 AND se2.student_id = sp.user_id)
                            ORDER BY (se2.school_year = sp.school_year) DESC, (se2.status = "submitted") DESC, se2.id DESC
                            LIMIT 1
                        )
                        LEFT JOIN teacher_evaluations te ON te.id = (
                            SELECT te2.id FROM teacher_evaluations te2
                            WHERE te2.student_id = sp.id OR (sp.user_id IS NOT NULL AND sp.user_id > 0 AND te2.student_id = sp.user_id)
                            ORDER BY (te2.school_year = sp.school_year) DESC, (te2.status = "submitted") DESC, te2.id DESC
                            LIMIT 1
                        )
                        LEFT JOIN final_grades fg ON fg.id = (
                            SELECT fg2.id FROM final_grades fg2
                            WHERE fg2.student_id = sp.id OR (sp.user_id IS NOT NULL AND sp.user_id > 0 AND fg2.student_id = sp.user_id)
                            ORDER BY (fg2.school_year = sp.school_year) DESC, fg2.id DESC
                            LIMIT 1
                        )
                        WHERE sp.status = \'active\'
                    ';
                    $params = [];
                    if ($schoolYear)  { $q .= ' AND sp.school_year = ?'; $params[] = $schoolYear; }
                    if ($semester)    { $q .= ' AND sp.semester = ?'; $params[] = $semester; }
                    if ($strand)      { $q .= ' AND (sp.track = ? OR sp.strand = ?)'; $params[] = $strand; $params[] = $strand; }
                    if ($section)     { $q .= ' AND sp.section = ?'; $params[] = $section; }
                    if ($isTeacherScope) {
                        $applyTeacherScope($q, $params, 'sp');
                    } elseif ($teacherUser) {
                        $q .= ' AND (sp.teacher_username = ? OR sp.monitor_username = ?)'; $params[] = $teacherUser; $params[] = $teacherUser;
                    }
                    if ($companyName) { $q .= ' AND sp.company_assignment LIKE ?'; $params[] = "%{$companyName}%"; }
                    $q .= ' GROUP BY sp.id ORDER BY sp.full_name ASC';
                    $stmt = $pdo->prepare($q);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'evaluation_grade', 'count' => count($rows), 'data' => $rows]);
                }

                
                
                case 'industry_capacity': {
                    $stmt = $pdo->query('
                        SELECT p.id, p.company_name, p.slots_available, p.industry_type, p.moa_status, p.is_active,
                               COUNT(DISTINCT sa.student_id) AS assigned_count,
                               (p.slots_available - COUNT(DISTINCT sa.student_id)) AS available_slots
                        FROM partners p
                        LEFT JOIN student_assignments sa ON sa.partner_id = p.id AND sa.status IN (\'assigned\',\'active\')
                        GROUP BY p.id
                        ORDER BY p.company_name ASC
                    ');
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    jsonSuccess(['type' => 'industry_capacity', 'count' => count($rows), 'data' => $rows]);
                }

                default:
                    jsonError("Unknown report type: {$reportType}. Valid types: student_assignment, industry, teacher_monitoring, strand, section, attendance, document_compliance, evaluation_grade, industry_capacity", 400);
            }
        }

        
        
        $sessionUser = requireAuth(['student', 'teacher', 'monitor', 'supervisor', 'admin']);
        $callerRole  = strtolower($sessionUser['role'] ?? '');
        $username = trim($_GET['username'] ?? '');
        $teacherUser2 = trim($_GET['teacher_username'] ?? ($_GET['teacher'] ?? ''));
        $teacherId   = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;

        if ($callerRole === 'student' && ($teacherUser2 !== '' || $teacherId > 0)) {
            $verifiedTeacher = lookupUserByUsernameOrId($pdo, $teacherUser2, $teacherId);
            if ($verifiedTeacher && in_array(strtolower($verifiedTeacher['role'] ?? ''), ['teacher', 'adviser', 'monitor', 'coordinator', 'admin', 'supervisor'], true)) {
                $callerRole = strtolower($verifiedTeacher['role']);
                $sessionUser = $verifiedTeacher;
            }
        }
        if ($callerRole === 'student') {
            $username = !empty($sessionUser['username']) ? $sessionUser['username'] : $username;
        }
        $studentId   = ($callerRole === 'student') ? 0 : (isset($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['studentId']) ? (int)$_GET['studentId'] : 0));
        if (in_array($callerRole, ['teacher', 'monitor', 'adviser', 'coordinator'], true) && empty($teacherUser2) && empty($teacherId)) {
            $teacherUser2 = $sessionUser['username'] ?? '';
            $teacherId = (int)($sessionUser['id'] ?? 0);
        }
        $companyN    = trim($_GET['company'] ?? ($_GET['company_name'] ?? ''));
        if ($callerRole === 'supervisor' && empty($companyN)) {
            $companyN = $sessionUser['company_assignment'] ?? ($sessionUser['company'] ?? '');
        }
        $date        = trim($_GET['date'] ?? '');
        $schoolYearJ = trim($_GET['school_year'] ?? '');
        $semesterJ   = trim($_GET['semester'] ?? '');

        $query    = '
            SELECT j.*, sp.id AS student_profile_id, sp.company_assignment AS profile_company
            FROM accomplishment_journals j
            LEFT JOIN student_profiles sp ON (
                sp.user_id = (SELECT u.id FROM users u WHERE LOWER(TRIM(u.username)) = LOWER(TRIM(j.username)) LIMIT 1)
                OR (j.username != \'\' AND LOWER(TRIM(sp.email)) = LOWER(TRIM(j.username)))
                OR (j.student_name != \'\' AND LOWER(TRIM(sp.full_name)) = LOWER(TRIM(j.student_name)))
            )
        ';
        $params   = [];
        $conditions = [];

        if ($studentId > 0) {
            $conditions[] = '(LOWER(TRIM(j.username)) = LOWER(TRIM((SELECT username FROM users WHERE id = ? LIMIT 1))) OR LOWER(TRIM(j.student_name)) = LOWER(TRIM((SELECT full_name FROM users WHERE id = ? LIMIT 1))) OR sp.id = ?)';
            $params[] = $studentId; $params[] = $studentId; $params[] = $studentId;
        } elseif ($username !== '') {
            $conditions[] = '(LOWER(TRIM(j.username)) = LOWER(TRIM(?)) OR LOWER(TRIM(j.student_name)) = LOWER(TRIM(?)) OR j.username IN (SELECT username FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))))';
            $params[] = $username; $params[] = $username; $params[] = $username;
        }

        if ($teacherId > 0 || $teacherUser2 !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser2, $sessionUser);
            if ($tCtx['isMonitor']) {
                [$tPred, $tSubParams] = buildStudentMonitorScopeSql('sp2', $tCtx, $pdo);
            } else {
                [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql('sp2', $tCtx, $pdo);
                $tSubWhere = [$monFallbackSql];
                $tSubParams = $monFallbackParams;
                if ($teacherId > 0) {
                    $tSubWhere[] = 'sp2.teacher_id = ?';
                    $tSubParams[] = $teacherId;
                }
                if ($teacherUser2 !== '') {
                    $tSubWhere[] = 'LOWER(TRIM(sp2.teacher_username)) = LOWER(TRIM(?))';
                    $tSubParams[] = $teacherUser2;
                }
                $adviserSection = $tCtx['section'];
                $adviserTrack = $tCtx['track'];
                if ($adviserSection !== '') {
                    $tSubWhere[] = '((sp2.teacher_id IS NULL OR sp2.teacher_id = 0) AND TRIM(COALESCE(sp2.teacher_username, "")) = "" AND LOWER(TRIM(sp2.section)) = LOWER(TRIM(?)) AND (? = "" OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(sp2.strand), ""), TRIM(sp2.track), "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) OR LOWER(REPLACE(TRIM(COALESCE(sp2.track, "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", ""))))';
                    $tSubParams[] = $adviserSection;
                    $tSubParams[] = $adviserTrack;
                    $tSubParams[] = $adviserTrack;
                    $tSubParams[] = $adviserTrack;
                }
                $tPred = implode(' OR ', $tSubWhere);
            }
            $conditions[] = "(
                LOWER(TRIM(j.username)) IN (SELECT LOWER(TRIM(u.username)) FROM users u INNER JOIN student_profiles sp2 ON sp2.user_id = u.id WHERE {$tPred})
                OR LOWER(TRIM(j.username)) IN (SELECT LOWER(TRIM(sp2.email)) FROM student_profiles sp2 WHERE sp2.email IS NOT NULL AND sp2.email != '' AND ({$tPred}))
                OR LOWER(TRIM(j.student_name)) IN (SELECT LOWER(TRIM(sp2.full_name)) FROM student_profiles sp2 WHERE sp2.full_name IS NOT NULL AND sp2.full_name != '' AND ({$tPred}))
            )";
            for ($repIdx = 0; $repIdx < 3; $repIdx++) {
                foreach ($tSubParams as $tp) $params[] = $tp;
            }
        }

        $supervisorId = isset($_GET['supervisor_id']) ? (int)$_GET['supervisor_id'] : (isset($_GET['supervisorId']) ? (int)$_GET['supervisorId'] : 0);
        $supervisorUser = trim($_GET['supervisor_username'] ?? ($_GET['supervisorUsername'] ?? ($_GET['supervisor'] ?? '')));
        if ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'supervisor') {
            if ($supervisorId <= 0 && !empty($sessionUser['id'])) $supervisorId = (int)$sessionUser['id'];
            if ($supervisorUser === '' && !empty($sessionUser['username'])) $supervisorUser = $sessionUser['username'];
        }
        $isSupervisorQuery = ($callerRole === 'supervisor' || $supervisorId > 0 || $supervisorUser !== '');
        if ($isSupervisorQuery) {
            $supRepWhere = [];
            $supRepParams = [];
            if ($supervisorId > 0) {
                $supRepWhere[] = 'sp.id IN (SELECT id FROM student_profiles WHERE supervisor_id = ? OR id IN (SELECT student_id FROM student_assignments WHERE supervisor_id = ?))';
                $supRepParams[] = $supervisorId;
                $supRepParams[] = $supervisorId;
            }
            if ($supervisorUser !== '') {
                $supRepWhere[] = 'sp.id IN (SELECT id FROM student_profiles WHERE LOWER(TRIM(supervisor_username)) = LOWER(TRIM(?)) OR id IN (SELECT student_id FROM student_assignments WHERE LOWER(TRIM(supervisor_username)) = LOWER(TRIM(?))))';
                $supRepParams[] = $supervisorUser;
                $supRepParams[] = $supervisorUser;
            }
            if ($companyN !== '') {
                $supRepWhere[] = 'LOWER(TRIM(j.company_name)) = LOWER(TRIM(?))';
                $supRepParams[] = $companyN;
                $supRepWhere[] = 'LOWER(TRIM(sp.company_assignment)) = LOWER(TRIM(?))';
                $supRepParams[] = $companyN;
            }
            if (!empty($supRepWhere)) {
                $conditions[] = '(' . implode(' OR ', $supRepWhere) . ')';
                foreach ($supRepParams as $p) $params[] = $p;
            }
        } elseif ($companyN !== '') {
            $conditions[] = '(LOWER(TRIM(j.company_name)) = LOWER(TRIM(?)) OR LOWER(TRIM(sp.company_assignment)) = LOWER(TRIM(?)))';
            $params[] = $companyN;
            $params[] = $companyN;
        }
        if ($date !== '')     { $conditions[] = 'j.journal_date = ?'; $params[] = $date; }
        if ($schoolYearJ !== '') { $conditions[] = 'j.school_year = ?'; $params[] = $schoolYearJ; }
        if ($semesterJ !== '') { $conditions[] = 'j.semester = ?'; $params[] = $semesterJ; }

        if (!empty($conditions)) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $query .= ' ORDER BY j.journal_date DESC, j.created_at DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $rows = [];
        $seenJournalIds = [];
        foreach ($rawRows as $r) {
            $jid = (int)($r['id'] ?? 0);
            if ($jid > 0 && isset($seenJournalIds[$jid])) {
                continue;
            }
            if ($jid > 0) {
                $seenJournalIds[$jid] = true;
            }
            $rows[] = $r;
        }

        $data = array_map(function($r) {
            return [
                'id'                  => (int)$r['id'],
                'studentId'           => (int)($r['student_profile_id'] ?? 0),
                'studentName'         => $r['student_name'],
                'username'            => $r['username'],
                'companyName'         => !empty($r['company_name']) ? $r['company_name'] : ($r['profile_company'] ?? ''),
                'date'                => $r['journal_date'],
                'dayNumber'           => !empty($r['day_number']) ? (int)$r['day_number'] : null,
                'timeIn'              => $r['time_in'],
                'timeOut'             => $r['time_out'],
                'hoursRendered'       => (float)($r['hours_rendered'] ?? 0),
                'tasksCompleted'      => $r['tasks_completed'],
                'skillsApplied'       => $r['skills_applied'],
                'problemsEncountered' => $r['problems_encountered'],
                'solutionsApplied'    => $r['solutions_applied'],
                'reflection'          => $r['reflection'],
                'photoAttachments'    => $r['photo_attachments'],
                'captions'            => $r['captions'] ?? null,
                'supervisorRemarks'   => $r['supervisor_remarks'],
                'teacherRemarks'      => $r['teacher_remarks'],
                'status'              => $r['status'],
                'schoolYear'          => $r['school_year'] ?? '2026-2027',
                'semester'            => $r['semester'] ?? '1st Semester',
                'createdAt'           => $r['created_at']
            ];
        }, $rows);

        jsonSuccess($data);
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();
        $sessionUser = requireAuth(['student', 'teacher', 'monitor', 'admin']);
        $actorRole   = strtolower($sessionUser['role'] ?? 'student');

        $studentName = trim($input['studentName'] ?? ($sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? '')));
        $username    = trim($input['username'] ?? ($sessionUser['username'] ?? ''));
        $companyName = trim($input['companyName'] ?? ($sessionUser['companyAssignment'] ?? ($sessionUser['company'] ?? '')));

        if ($actorRole === 'student') {
            $username = $sessionUser['username'];
            $studentName = $sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? $studentName);
        }

        $spLookupStmt = $pdo->prepare('
            SELECT id, full_name, company_assignment, teacher_id, teacher_username, monitor_username, supervisor_username
            FROM student_profiles
            WHERE user_id = ?
               OR user_id IN (SELECT id FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)))
               OR (email IS NOT NULL AND email != \'\' AND LOWER(TRIM(email)) = LOWER(TRIM(?)))
               OR (full_name IS NOT NULL AND full_name != \'\' AND LOWER(TRIM(full_name)) = LOWER(TRIM(?)))
            LIMIT 1
        ');
        $spLookupStmt->execute([$sessionUser['id'] ?? 0, $username, $username, $studentName]);
        $spRow = $spLookupStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        if (empty($studentName) && !empty($spRow['full_name'])) {
            $studentName = trim((string)$spRow['full_name']);
        }
        $invalidCompanyValues = ['', 'not assigned', 'unassigned', 'none', 'null', 'n/a'];
        if (in_array(strtolower($companyName), $invalidCompanyValues, true) && !empty($spRow['company_assignment'])) {
            $companyName = trim((string)$spRow['company_assignment']);
        }
        $date        = trim($input['date'] ?? date('Y-m-d'));

        $matchedDtr = null;
        $recTimeIn = '';
        $recTimeOut = '';

        if ($actorRole === 'student') {
            $comp = checkStudentRequirementCompliance($pdo, $username);
            if (!$comp['compliant']) {
                jsonError('Access Restricted: You must have all required immersion documents approved before submitting journals.', 403, [
                    'complianceGate' => true,
                    'missing'        => $comp['missing']
                ]);
            }

            $dtrShiftDate = substr($date, 0, 10);
            $spIdForDtr = (int)($spRow['id'] ?? 0);
            $uidForDtr = (int)($sessionUser['id'] ?? 0);
            $dtrStmt = $pdo->prepare("
                SELECT id, time_in, time_out, am_time_in, am_time_out, pm_time_in, pm_time_out, hours_rendered, status
                FROM dtr_records
                WHERE shift_date = ?
                  AND LOWER(TRIM(COALESCE(status, ''))) NOT IN ('absent', 'unexcused', 'make-up duty')
                  AND (
                      (student_id = ? AND ? > 0)
                      OR (student_id = ? AND ? > 0)
                      OR LOWER(TRIM(username)) = LOWER(TRIM(?))
                      OR (? != '' AND LOWER(TRIM(student_name)) = LOWER(TRIM(?)))
                  )
                ORDER BY id DESC
            ");
            $dtrStmt->execute([$dtrShiftDate, $spIdForDtr, $spIdForDtr, $uidForDtr, $uidForDtr, $username, $studentName, $studentName]);
            $dtrRows = $dtrStmt->fetchAll(PDO::FETCH_ASSOC);

            $validTime = static function ($v): string {
                $s = trim((string)($v ?? ''));
                if ($s === '' || $s === '--' || $s === '—' || strtolower($s) === 'null' || $s === '00:00' || $s === '00:00:00') {
                    return '';
                }
                if (preg_match('/(\d{1,2}):(\d{2})/', $s, $m)) {
                    $hm = str_pad((string)(int)$m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
                    return $hm === '00:00' ? '' : $hm;
                }
                return '';
            };

            $hasClockedInOnly = false;
            foreach ($dtrRows as $dtrRow) {
                $candIn = $validTime($dtrRow['time_in'] ?? '') ?: ($validTime($dtrRow['am_time_in'] ?? '') ?: $validTime($dtrRow['pm_time_in'] ?? ''));
                $candOut = $validTime($dtrRow['time_out'] ?? '') ?: ($validTime($dtrRow['pm_time_out'] ?? '') ?: $validTime($dtrRow['am_time_out'] ?? ''));
                if ($candIn !== '' && $candOut !== '') {
                    $matchedDtr = $dtrRow;
                    $recTimeIn = $candIn;
                    $recTimeOut = $candOut;
                    break;
                }
                if ($candIn !== '') {
                    $hasClockedInOnly = true;
                }
            }

            if (!$matchedDtr) {
                if ($hasClockedInOnly) {
                    jsonError("You must complete Time Out for {$dtrShiftDate} before submitting a Daily Learning Journal.", 403, ['attendanceGate' => true]);
                }
                jsonError("You must complete both Time In and Time Out for {$dtrShiftDate} before submitting a Daily Learning Journal.", 403, ['attendanceGate' => true]);
            }
        }

        $timeIn    = trim($input['timeIn'] ?? '08:00');
        $timeOut   = trim($input['timeOut'] ?? '17:00');
        $hours     = isset($input['hoursRendered']) ? (float)$input['hoursRendered'] : 8.0;

        if ($matchedDtr) {
            $timeIn = $recTimeIn;
            $timeOut = $recTimeOut;
            if ((float)($matchedDtr['hours_rendered'] ?? 0) > 0) {
                $hours = round((float)$matchedDtr['hours_rendered'], 2);
            } else {
                $inParts = array_map('intval', explode(':', $recTimeIn));
                $outParts = array_map('intval', explode(':', $recTimeOut));
                $startMins = $inParts[0] * 60 + $inParts[1];
                $endMins = $outParts[0] * 60 + $outParts[1];
                if ($endMins > $startMins) {
                    $totalMins = $endMins - $startMins;
                    if ($startMins < 720 && $endMins > 720) {
                        $overlap = min($endMins, 780) - max($startMins, 720);
                        if ($overlap > 0) $totalMins = max(0, $totalMins - $overlap);
                    }
                    $hours = round(min(8.0, $totalMins / 60.0), 2);
                } else {
                    $hours = 0.0;
                }
            }
        }
        $tasks     = trim($input['tasksCompleted'] ?? $input['activitySummary'] ?? 'Performed daily work immersion assignments.');
        $skills    = trim($input['skillsApplied'] ?? $input['skillsLearned'] ?? '');
        $problems  = trim($input['problemsEncountered'] ?? 'None');
        $solutions = trim($input['solutionsApplied'] ?? '');
        $reflection= trim($input['reflection'] ?? '');
        $photos    = is_array($input['photoAttachments'] ?? null)
                         ? json_encode($input['photoAttachments'])
                         : trim($input['photoAttachments'] ?? '');
        $captions  = is_array($input['captions'] ?? null)
                         ? json_encode($input['captions'])
                         : trim($input['captions'] ?? '');
        $schoolYear= trim($input['schoolYear'] ?? ($input['school_year'] ?? '2026-2027'));
        $semester  = trim($input['semester'] ?? '1st Semester');
        $dayNumber = isset($input['dayNumber']) ? (int)$input['dayNumber'] : (isset($input['day_number']) ? (int)$input['day_number'] : null);

        $existingStmt = $pdo->prepare('
            SELECT id FROM accomplishment_journals
            WHERE (LOWER(TRIM(username)) = LOWER(TRIM(?)) OR (student_name != \'\' AND LOWER(TRIM(student_name)) = LOWER(TRIM(?))))
              AND journal_date = ?
            ORDER BY id DESC LIMIT 1
        ');
        $existingStmt->execute([$username, $studentName, $date]);
        $existingJournalId = (int)($existingStmt->fetchColumn() ?: 0);

        if ($existingJournalId > 0) {
            $updStmt = $pdo->prepare('
                UPDATE accomplishment_journals
                SET student_name = ?, username = ?, company_name = ?, day_number = COALESCE(?, day_number),
                    time_in = ?, time_out = ?, hours_rendered = ?, tasks_completed = ?,
                    skills_applied = ?, problems_encountered = ?, solutions_applied = ?, reflection = ?,
                    photo_attachments = ?, captions = ?, school_year = ?, semester = ?, status = ?
                WHERE id = ?
            ');
            $updStmt->execute([
                $studentName, $username, $companyName, $dayNumber, $timeIn, $timeOut, $hours,
                $tasks, $skills, $problems, $solutions, $reflection,
                $photos, $captions, $schoolYear, $semester, 'submitted', $existingJournalId
            ]);
            $id = $existingJournalId;
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO accomplishment_journals
                 (student_name, username, company_name, journal_date, day_number, time_in, time_out, hours_rendered,
                  tasks_completed, skills_applied, problems_encountered, solutions_applied, reflection,
                  photo_attachments, captions, school_year, semester, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $studentName, $username, $companyName, $date, $dayNumber, $timeIn, $timeOut, $hours,
                $tasks, $skills, $problems, $solutions, $reflection,
                $photos, $captions, $schoolYear, $semester, 'submitted'
            ]);
            $id = (int)$pdo->lastInsertId();
        }

        // Sync Accomplishment Day 1-10 to portfolio_activities (Activities 11 to 20)
        if ($dayNumber !== null && $dayNumber >= 1 && $dayNumber <= 10) {
            $actNum = 10 + $dayNumber;
            try {
                $actTitle = "Day {$dayNumber} Accomplishment Report";
                $spSt = $pdo->prepare("SELECT id FROM student_profiles WHERE user_id = (SELECT id FROM users WHERE username = ? LIMIT 1) OR email = ? OR full_name = ? LIMIT 1");
                $spSt->execute([$username, $username, $studentName]);
                $stuProfId = (int)($spSt->fetchColumn() ?: 0);

                $pStmt = $pdo->prepare("
                    INSERT INTO portfolio_activities (
                        activity_number, activity_title, student_id, student_name, username, 
                        content, status, submitted_at, updated_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, 
                        ?, 'submitted', NOW(), NOW()
                    )
                    ON DUPLICATE KEY UPDATE 
                        student_name = VALUES(student_name),
                        username = VALUES(username),
                        content = VALUES(content),
                        status = 'submitted',
                        submitted_at = NOW(),
                        updated_at = NOW()
                ");
                $pStmt->execute([$actNum, $actTitle, $stuProfId, $studentName, $username, $tasks]);
            } catch (Throwable $pe) {}
        }

        $actor = actorFromRequest($input);
        logAudit($pdo, $username, $actor['userId'], 'Submitted Daily Accomplishment Journal', 'journal', $id, 'success', "Journal submitted for {$date}");

        // Daily journals are sent only to the student's own adviser (never broadcast to other advisers).
        $adviserUser = trim((string)($spRow['teacher_username'] ?? ''));
        $adviserId = (int)($spRow['teacher_id'] ?? 0);
        if ($adviserUser === '' && $adviserId > 0) {
            try {
                $advStmt = $pdo->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
                $advStmt->execute([$adviserId]);
                $adviserUser = trim((string)($advStmt->fetchColumn() ?: ''));
            } catch (Throwable $e) {}
        }
        if ($adviserUser !== '') {
            $roleStmt = $pdo->prepare('SELECT role FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
            $roleStmt->execute([$adviserUser]);
            $actualRole = strtolower(trim((string)($roleStmt->fetchColumn() ?: 'teacher')));
            createNotification($pdo, $adviserUser, $actualRole ?: 'teacher', 'report_submitted', 'New Daily Learning Journal',
                "{$studentName} submitted a Daily Learning Journal for {$date}.", $id);
        }

        // Notify assigned host company supervisor(s) for daily journal endorsement
        try {
            $supUsersMap = [];
            $directSup = trim((string)($spRow['supervisor_username'] ?? ''));
            if ($directSup !== '') {
                $supUsersMap[strtolower($directSup)] = $directSup;
            }
            if (!empty($companyName)) {
                $supStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (LOWER(TRIM(company_assignment)) = LOWER(TRIM(?)) OR company_assignment LIKE ?)");
                $supStmt->execute([$companyName, "%{$companyName}%"]);
                foreach ($supStmt->fetchAll(PDO::FETCH_COLUMN) as $su) {
                    $suTrim = trim((string)$su);
                    if ($suTrim !== '') $supUsersMap[strtolower($suTrim)] = $suTrim;
                }
            }
            foreach ($supUsersMap as $supUser) {
                createNotification($pdo, $supUser, 'supervisor', 'report_submitted', 'Intern Daily Learning Journal',
                    "Intern {$studentName} submitted a Daily Learning Journal entry for {$date}.", $id);
            }
        } catch (Throwable $e) {}

        jsonSuccess(['id' => $id, 'studentName' => $studentName, 'date' => $date, 'status' => 'submitted']);
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        $input = getJsonInput();
        $id    = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $supervisorRemarks = trim($input['supervisorRemarks'] ?? '');

        if ($id <= 0) jsonError('Invalid Journal ID.');

        $sessionUser = requireAuth(['student', 'teacher', 'supervisor', 'admin']);
        $callerRole  = strtolower($sessionUser['role'] ?? 'guest');
        if ($callerRole !== 'supervisor') {
            jsonError('Forbidden: Only the supervisor can add remarks to a Daily Learning Journal.', 403);
        }

        if ($supervisorRemarks === '') {
            jsonError('Please enter a supervisor remark.');
        }

        $pdo->prepare('UPDATE accomplishment_journals SET supervisor_remarks = ? WHERE id = ?')
            ->execute([$supervisorRemarks, $id]);

        logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, 'Updated Supervisor Journal Remark', 'journal', $id);

        $jStmt = $pdo->prepare('SELECT username, student_name, journal_date FROM accomplishment_journals WHERE id = ?');
        $jStmt->execute([$id]);
        $jRow = $jStmt->fetch(PDO::FETCH_ASSOC);
        if ($jRow && !empty($jRow['username'])) {
            $title = 'Supervisor Remark Added';
            $msg   = "Your supervisor added a remark on your Daily Learning Journal for {$jRow['journal_date']}: {$supervisorRemarks}";
            createNotification($pdo, $jRow['username'], 'student', 'report_reviewed', $title, $msg, $id);
        }

        jsonSuccess(['updated' => true, 'id' => $id, 'supervisorRemarks' => $supervisorRemarks]);
    }

    
    
    if ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) jsonError('Invalid Journal ID.');
        $sessionUser = requireAuth(['admin', 'teacher', 'student']);
        $callerRole  = strtolower($sessionUser['role'] ?? '');
        if ($callerRole === 'student') {
            $stmt = $pdo->prepare('SELECT username FROM accomplishment_journals WHERE id = ?');
            $stmt->execute([$id]);
            $owner = $stmt->fetchColumn();
            if ($owner !== $sessionUser['username']) {
                jsonError('Forbidden: You can only delete your own journal entries.', 403);
            }
        }
        $pdo->prepare('DELETE FROM accomplishment_journals WHERE id = ?')->execute([$id]);
        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
