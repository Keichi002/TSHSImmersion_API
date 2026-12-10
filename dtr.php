<?php

date_default_timezone_set('Asia/Manila');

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
        CREATE TABLE IF NOT EXISTS dtr_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NULL,
            student_name VARCHAR(255) NOT NULL,
            username VARCHAR(50) NOT NULL,
            lrn VARCHAR(50) NULL,
            section VARCHAR(50) NULL,
            company_name VARCHAR(255) NULL,
            teacher_id INT NULL,
            teacher_username VARCHAR(50) NULL,
            shift_date DATE NOT NULL,
            time_in TIME NOT NULL,
            time_out TIME NULL,
            total_duration VARCHAR(50) NULL,
            hours_rendered DECIMAL(5,2) DEFAULT 0.00,
            location_in VARCHAR(255) NULL,
            location_out VARCHAR(255) NULL,
            verification_method VARCHAR(50) NOT NULL DEFAULT 'standard',
            supervisor_status ENUM('pending', 'approved', 'flagged') DEFAULT 'pending',
            teacher_status ENUM('pending', 'verified', 'flagged') DEFAULT 'pending',
            status ENUM('Present', 'Late', 'Absent', 'Completed', 'Approved', 'Flagged', 'present', 'late', 'absent', 'completed', 'approved', 'flagged') DEFAULT 'Present',
            remarks TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_username (username),
            INDEX idx_student_id (student_id),
            INDEX idx_teacher_id (teacher_id),
            INDEX idx_teacher_username (teacher_username),
            INDEX idx_shift_date (shift_date),
            INDEX idx_status (status),
            INDEX idx_teacher_status (teacher_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN student_id INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN lrn VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN section VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN total_duration VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN am_time_in TIME NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN am_time_out TIME NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN pm_time_in TIME NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN pm_time_out TIME NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN teacher_id INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN teacher_username VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN verification_method VARCHAR(50) NOT NULL DEFAULT 'standard'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN late_reason TEXT NULL AFTER remarks"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN timeout_reason TEXT NULL AFTER late_reason"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN early_leave TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN early_leave_reason TEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN absence_reason TEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN sync_id VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN photo_data MEDIUMTEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN school_year VARCHAR(20) NOT NULL DEFAULT '2026-2027'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN semester VARCHAR(20) NOT NULL DEFAULT '1st Semester'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN lat_in DECIMAL(10,7) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN lng_in DECIMAL(10,7) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN lat_out DECIMAL(10,7) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN lng_out DECIMAL(10,7) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records MODIFY COLUMN time_in TIME NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records MODIFY COLUMN status VARCHAR(50) NOT NULL DEFAULT 'Present'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE dtr_records ADD COLUMN make_up_location VARCHAR(255) NULL"); } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];
    // Automatic shift auto-close and auto-timeout (8h credit) remain disabled:
    // students must explicitly Time In and Time Out to earn hours.
    // However, once the configured shift_end_time has passed on a scheduled workday,
    // deployed active students with no attendance record for today are automatically marked Absent.
    try {
        $phpToday = date('Y-m-d');
        $phpTime = date('H:i:s');
        $phpDayShort = date('D', strtotime($phpToday));

        $configuredShiftEnd = '17:00:00';
        $wdList = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
        try {
            $settRow = $pdo->query('SELECT shift_end_time, workdays FROM system_settings ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if ($settRow) {
                $rawEnd = trim((string)($settRow['shift_end_time'] ?? ''));
                if (preg_match('/^\d{2}:\d{2}$/', $rawEnd)) {
                    $configuredShiftEnd = $rawEnd . ':00';
                } elseif (preg_match('/^\d{2}:\d{2}:\d{2}$/', $rawEnd)) {
                    $configuredShiftEnd = $rawEnd;
                }
                $rawWd = trim((string)($settRow['workdays'] ?? ''));
                if ($rawWd !== '') {
                    $parsedWd = array_values(array_filter(array_map('trim', explode(',', $rawWd))));
                    if (!empty($parsedWd)) {
                        $wdList = $parsedWd;
                    }
                }
            }
        } catch (Throwable $e) {}

        $isScheduledWorkday = in_array($phpDayShort, $wdList, true);
        if ($isScheduledWorkday && $phpTime >= $configuredShiftEnd) {
            $shiftEndLabel = date('g:i A', strtotime("{$phpToday} {$configuredShiftEnd}"));
            $autoAbsentRemark = "Automatically marked Absent (Did not time in before shift end at {$shiftEndLabel})";
            $pdo->prepare("
                INSERT INTO dtr_records (
                    student_id, student_name, username, lrn, section, company_name,
                    teacher_id, teacher_username, shift_date, time_in, time_out,
                    total_duration, hours_rendered, status, remarks
                )
                SELECT
                    sp.id, sp.full_name, u.username, sp.lrn, sp.section, sp.company_assignment,
                    sp.teacher_id, sp.teacher_username, ?, NULL, NULL,
                    '0h 0m', 0.00, 'Absent', ?
                FROM student_profiles sp
                INNER JOIN users u ON u.id = sp.user_id
                WHERE LOWER(TRIM(COALESCE(sp.status, ''))) = 'active'
                  AND LOWER(TRIM(COALESCE(u.status, ''))) = 'active'
                  AND sp.company_assignment IS NOT NULL
                  AND TRIM(sp.company_assignment) != ''
                  AND LOWER(TRIM(sp.company_assignment)) NOT IN ('not assigned', 'unassigned', 'none', 'null')
                  AND (u.created_at IS NULL OR u.created_at <= ?)
                  AND NOT EXISTS (
                      SELECT 1 FROM dtr_records d
                      WHERE (
                          (d.student_id IS NOT NULL AND d.student_id = sp.id)
                          OR LOWER(TRIM(COALESCE(d.username, ''))) = LOWER(TRIM(u.username))
                          OR LOWER(TRIM(COALESCE(d.student_name, ''))) = LOWER(TRIM(sp.full_name))
                      )
                        AND d.shift_date = ?
                  )
            ")->execute([$phpToday, $autoAbsentRemark, "{$phpToday} {$configuredShiftEnd}", $phpToday]);
        }
    } catch (Throwable $e) {}
  

    function formatTime12H(?string $timeStr): ?string {
        if (!$timeStr) return null;
        $ts = strtotime($timeStr);
        if ($ts === false) return $timeStr;
        return date('g:i A', $ts);
    }

    function calculateDurationText(int $diffSeconds): string {
        $hours = floor($diffSeconds / 3600);
        $minutes = floor(($diffSeconds % 3600) / 60);
        if ($hours > 0 && $minutes > 0) {
            return "{$hours}h {$minutes}m";
        } elseif ($hours > 0) {
            return "{$hours}h 0m";
        } else {
            return "{$minutes}m";
        }
    }

    function extractEarlyLeaveMeta(array $row): array {
        $reason = trim((string)($row['early_leave_reason'] ?? ''));
        $isEarly = !empty($row['early_leave']) || $reason !== '';
        $remarks = (string)($row['remarks'] ?? '');
        if ($reason === '' && preg_match('/\bEarly Leave:\s*([^|\r\n]+)/i', $remarks, $m)) {
            $reason = trim($m[1]);
            $isEarly = true;
        } elseif (!$isEarly && preg_match('/\bEarly Leave\b/i', $remarks)) {
            $isEarly = true;
        }
        return [
            'earlyLeave' => $isEarly,
            'earlyLeaveReason' => $reason !== '' ? $reason : null
        ];
    }

    function lookupStudentDetails(PDO $pdo, string $username, string $studentName): array {
        $stmt = $pdo->prepare("
            SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.track, sp.section, sp.company_assignment, sp.placement_status, sp.email,
                   sp.teacher_id, sp.teacher_username, sp.teacher_name, sp.supervisor_id, sp.supervisor_username,
                   u.company_assignment AS user_company_assignment,
                   (SELECT sa.partner_name FROM student_assignments sa WHERE sa.student_id = sp.id AND sa.partner_name IS NOT NULL AND TRIM(sa.partner_name) != '' ORDER BY sa.id DESC LIMIT 1) AS sa_partner_name
            FROM student_profiles sp 
            LEFT JOIN users u ON u.id = sp.user_id
            WHERE (sp.user_id IS NOT NULL AND LOWER(TRIM(COALESCE(u.username, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND LOWER(TRIM(COALESCE(sp.email, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND LOWER(TRIM(COALESCE(sp.full_name, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND sp.lrn = ?)
            ORDER BY (LOWER(TRIM(COALESCE(u.username, ''))) = LOWER(TRIM(?))) DESC
            LIMIT 1
        ");
        $stmt->execute([$username, $username, $username, $studentName, $studentName, $username, $username, $username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $rawCompany = trim((string)($row['company_assignment'] ?: ($row['sa_partner_name'] ?: ($row['user_company_assignment'] ?? ''))));
            $company = ($rawCompany !== '' && !in_array(strtolower($rawCompany), ['not assigned', 'unassigned', 'none', 'null'], true)) ? $rawCompany : null;
            $tId = !empty($row['teacher_id']) ? (int)$row['teacher_id'] : null;
            $tUser = !empty($row['teacher_username']) ? trim((string)$row['teacher_username']) : null;
            $tName = !empty($row['teacher_name']) ? trim((string)$row['teacher_name']) : null;

            if ((!$tId || !$tUser) && !empty($row['section'])) {
                try {
                    $tStmt = $pdo->prepare("
                        SELECT id, username, full_name
                        FROM users
                        WHERE role IN ('teacher', 'adviser')
                          AND LOWER(TRIM(COALESCE(section_assignment, ''))) = LOWER(TRIM(?))
                          AND (? = '' OR LOWER(TRIM(COALESCE(track, ''))) = '' OR LOWER(TRIM(COALESCE(track, ''))) = LOWER(TRIM(?)))
                        LIMIT 1
                    ");
                    $tStmt->execute([$row['section'], $row['track'] ?? '', $row['track'] ?? '']);
                    if ($tRow = $tStmt->fetch(PDO::FETCH_ASSOC)) {
                        $tId = $tId ?: (int)$tRow['id'];
                        $tUser = $tUser ?: $tRow['username'];
                        $tName = $tName ?: $tRow['full_name'];
                    }
                } catch (Throwable $e) {}
            }

            return [
                'student_id' => (int)$row['id'],
                'student_name' => $row['full_name'],
                'lrn' => $row['lrn'] ?? null,
                'section' => $row['section'] ?? null,
                'company_name' => $company,
                'placement_status' => $company ? 'assigned' : ($row['placement_status'] ?? 'unassigned'),
                'teacher_id' => $tId,
                'teacher_username' => $tUser,
                'teacher_name' => $tName
            ];
        }

        $uStmt = $pdo->prepare("SELECT id, full_name, username, email FROM users WHERE username = ? OR email = ? OR full_name = ? LIMIT 1");
        $uStmt->execute([$username, $username, $studentName]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            return [
                'student_id' => (int)$uRow['id'],
                'student_name' => $uRow['full_name'],
                'lrn' => '123' . str_pad((string)$uRow['id'], 9, '0', STR_PAD_LEFT),
                'section' => null,
                'company_name' => null,
                'placement_status' => 'unassigned',
                'teacher_id' => null,
                'teacher_username' => null,
                'teacher_name' => null
            ];
        }

        return [
            'student_id' => null,
            'student_name' => $studentName ?: $username,
            'lrn' => null,
            'section' => null,
            'company_name' => null,
            'placement_status' => 'unassigned',
            'teacher_id' => null,
            'teacher_username' => null,
            'teacher_name' => null
        ];
    }

    
    
    if ($method === 'GET') {
        $sessionUser = requireAuth(['student', 'teacher', 'supervisor', 'admin']);
        $authRole = strtolower($sessionUser['role'] ?? '');
        $authUsername = $sessionUser['username'] ?? '';

        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['studentId']) ? (int)$_GET['studentId'] : 0);
        $username = trim($_GET['username'] ?? ($_GET['student_name'] ?? ($_GET['studentName'] ?? '')));
        $teacherUser = trim($_GET['teacher_username'] ?? ($_GET['teacher'] ?? ''));
        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;

        if ($authRole === 'student' && ($teacherUser !== '' || $teacherId > 0)) {
            $verifiedTeacher = lookupUserByUsernameOrId($pdo, $teacherUser, $teacherId);
            if ($verifiedTeacher && in_array(strtolower($verifiedTeacher['role'] ?? ''), ['teacher', 'adviser', 'monitor', 'coordinator', 'admin', 'supervisor'], true)) {
                $authRole = strtolower($verifiedTeacher['role']);
                $authUsername = $verifiedTeacher['username'];
            }
        }
        if ($authRole === 'student') {
            $username = $authUsername;
        }
        $companyName = trim($_GET['company'] ?? ($_GET['company_name'] ?? ''));
        $date = trim($_GET['date'] ?? '');
        $section = trim($_GET['section'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $search = trim($_GET['search'] ?? '');
        $today = date('Y-m-d');
        $serverTime = date('H:i:s');

        $query = 'SELECT * FROM dtr_records';
        $params = [];
        $conditions = [];

        if ($studentId > 0) {
            $conditions[] = '(student_id = ? OR LOWER(TRIM(COALESCE(username, ""))) = (SELECT LOWER(TRIM(username)) FROM users WHERE id = ? LIMIT 1))';
            $params[] = $studentId;
            $params[] = $studentId;
        } elseif ($username !== '') {
            $stuLookup = lookupStudentDetails($pdo, $username, $username);
            $resolvedStuId = (int)($stuLookup['student_id'] ?? 0);
            $resolvedStuName = trim((string)($stuLookup['student_name'] ?? ''));
            $conditions[] = '(
                (? > 0 AND student_id = ?)
                OR LOWER(TRIM(COALESCE(username, ""))) = LOWER(TRIM(?))
                OR LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?))
                OR (? != "" AND LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?)))
                OR LOWER(TRIM(COALESCE(username, ""))) IN (SELECT LOWER(TRIM(username)) FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)))
            )';
            $params[] = $resolvedStuId;
            $params[] = $resolvedStuId;
            $params[] = $username;
            $params[] = $username;
            $params[] = $resolvedStuName;
            $params[] = $resolvedStuName;
            $params[] = $username;
        }

        if ($teacherId > 0 || $teacherUser !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser);
            $tSection = $tCtx['section'];
            $tTrack = $tCtx['track'];
            $isMonitorDtrActor = $tCtx['isMonitor'];

            if ($isMonitorDtrActor) {
                [$spAssignCond, $spAssignParams] = buildStudentMonitorScopeSql('student_profiles', $tCtx, $pdo);
                $conditions[] = "(
                    dtr_records.student_id IN (
                        SELECT id FROM student_profiles WHERE {$spAssignCond}
                    )
                    OR dtr_records.student_id IN (
                        SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ({$spAssignCond})
                    )
                    OR dtr_records.username IN (SELECT email FROM student_profiles WHERE {$spAssignCond})
                    OR dtr_records.username IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ({$spAssignCond})))
                    OR LOWER(TRIM(COALESCE(dtr_records.student_name, \"\"))) IN (
                        SELECT LOWER(TRIM(COALESCE(full_name, \"\"))) FROM student_profiles WHERE {$spAssignCond}
                    )
                )";
                $params = array_merge(
                    $params,
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams
                );
            } else {
                $sectionCondSql = '(? != "" AND LOWER(TRIM(COALESCE(section, ""))) = LOWER(TRIM(?)) AND (? = "" OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(strand), ""), TRIM(track), "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) OR LOWER(REPLACE(TRIM(COALESCE(track, "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", ""))))';
                [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql('student_profiles', $tCtx, $pdo);

                $spAssignCond = "
                    (teacher_id = ? AND ? > 0)
                    OR (teacher_username IS NOT NULL AND teacher_username != \"\" AND LOWER(TRIM(teacher_username)) = LOWER(TRIM(?)))
                    OR ({$monFallbackSql})
                    OR {$sectionCondSql}";

                $spAssignParams = array_merge(
                    [$teacherId, $teacherId, $teacherUser],
                    $monFallbackParams,
                    [$tSection, $tSection, $tTrack, $tTrack, $tTrack]
                );

                $conditions[] = "(
                    dtr_records.teacher_id = ? 
                    OR (dtr_records.teacher_username IS NOT NULL AND dtr_records.teacher_username != \"\" AND LOWER(TRIM(dtr_records.teacher_username)) = LOWER(TRIM(?)))
                    OR dtr_records.student_id IN (
                        SELECT id FROM student_profiles WHERE {$spAssignCond}
                    )
                    OR dtr_records.student_id IN (
                        SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ({$spAssignCond})
                    )
                    OR dtr_records.username IN (SELECT email FROM student_profiles WHERE {$spAssignCond})
                    OR dtr_records.username IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ({$spAssignCond})))
                    OR LOWER(TRIM(COALESCE(dtr_records.student_name, \"\"))) IN (
                        SELECT LOWER(TRIM(COALESCE(full_name, \"\"))) FROM student_profiles WHERE {$spAssignCond}
                    )
                )";
                $params = array_merge(
                    $params,
                    [$teacherId, $teacherUser],
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams,
                    $spAssignParams
                );
            }
        }

        $supervisorId = isset($_GET['supervisor_id']) ? (int)$_GET['supervisor_id'] : (isset($_GET['supervisorId']) ? (int)$_GET['supervisorId'] : 0);
        $supervisorUser = trim($_GET['supervisor_username'] ?? ($_GET['supervisorUsername'] ?? ($_GET['supervisor'] ?? '')));
        if ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'supervisor') {
            if ($supervisorId <= 0 && !empty($sessionUser['id'])) $supervisorId = (int)$sessionUser['id'];
            if ($supervisorUser === '' && !empty($sessionUser['username'])) $supervisorUser = $sessionUser['username'];
        }
        if ($supervisorId > 0 || $supervisorUser !== '') {
            $supCompany = $companyName;
            if ($supCompany === '') {
                try {
                    if ($supervisorId > 0) {
                        $scStmt = $pdo->prepare('SELECT company_assignment FROM users WHERE id = ? LIMIT 1');
                        $scStmt->execute([$supervisorId]);
                    } else {
                        $scStmt = $pdo->prepare('SELECT company_assignment FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
                        $scStmt->execute([$supervisorUser]);
                    }
                    $supCompany = trim((string)($scStmt->fetchColumn() ?: ''));
                } catch (Throwable $e) {}
            }

            $supDtrWhere = [];
            $supDtrParams = [];
            if ($supervisorId > 0) {
                $supDtrWhere[] = 'dtr_records.student_id IN (SELECT id FROM student_profiles WHERE supervisor_id = ? OR id IN (SELECT student_id FROM student_assignments WHERE supervisor_id = ?))';
                $supDtrParams[] = $supervisorId;
                $supDtrParams[] = $supervisorId;
                $supDtrWhere[] = 'dtr_records.student_id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND supervisor_id = ?)';
                $supDtrParams[] = $supervisorId;
            }
            if ($supervisorUser !== '') {
                $supDtrWhere[] = 'dtr_records.student_id IN (SELECT id FROM student_profiles WHERE LOWER(TRIM(COALESCE(supervisor_username, ""))) = LOWER(TRIM(?)) OR id IN (SELECT student_id FROM student_assignments WHERE LOWER(TRIM(COALESCE(supervisor_username, ""))) = LOWER(TRIM(?))))';
                $supDtrParams[] = $supervisorUser;
                $supDtrParams[] = $supervisorUser;
            }
            if ($supCompany !== '') {
                $supDtrWhere[] = 'LOWER(TRIM(COALESCE(dtr_records.company_name, ""))) = LOWER(TRIM(?))';
                $supDtrParams[] = $supCompany;
                $supDtrWhere[] = 'dtr_records.student_id IN (SELECT id FROM student_profiles WHERE LOWER(TRIM(COALESCE(company_assignment, ""))) = LOWER(TRIM(?)))';
                $supDtrParams[] = $supCompany;
                $supDtrWhere[] = 'dtr_records.student_id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND LOWER(TRIM(COALESCE(company_assignment, ""))) = LOWER(TRIM(?)))';
                $supDtrParams[] = $supCompany;
            }
            if (!empty($supDtrWhere)) {
                $conditions[] = '(' . implode(' OR ', $supDtrWhere) . ')';
                foreach ($supDtrParams as $p) $params[] = $p;
            }
        } elseif ($companyName !== '') {
            $conditions[] = '(company_name = ? OR company_name LIKE ?)';
            $params[] = $companyName;
            $params[] = "%{$companyName}%";
        }

        if ($date !== '') {
            $filterDate = $date === 'today' ? $today : $date;
            $conditions[] = 'shift_date = ?';
            $params[] = $filterDate;
        }
        if ($section !== '' && strtolower($section) !== 'all') {
            $conditions[] = 'section LIKE ?';
            $params[] = "%{$section}%";
        }
        if ($status !== '' && strtolower($status) !== 'all') {
            if (strtolower($status) === 'active') {
                $conditions[] = 'time_out IS NULL';
            } else {
                $conditions[] = 'status = ?';
                $params[] = ucfirst($status);
            }
        }
        if ($search !== '') {
            $conditions[] = '(student_name LIKE ? OR lrn LIKE ? OR company_name LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }
        $schoolYear = trim($_GET['school_year'] ?? ($_GET['schoolYear'] ?? ''));
        $semester   = trim($_GET['semester'] ?? '');
        if ($schoolYear !== '' && strtolower($schoolYear) !== 'all') {
            $conditions[] = 'school_year = ?';
            $params[] = $schoolYear;
        }
        if ($semester !== '' && strtolower($semester) !== 'all') {
            $conditions[] = 'semester = ?';
            $params[] = $semester;
        }

        if (!empty($conditions)) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $query .= ' ORDER BY shift_date DESC, created_at DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Exclude any weekend (Saturday/Sunday) Absent records without an actual time_in
        $rows = array_values(array_filter($rows, function ($r) {
            $st = strtolower(trim((string)($r['status'] ?? '')));
            if ($st === 'absent' && empty($r['time_in']) && !empty($r['shift_date'])) {
                $dow = (int)date('N', strtotime($r['shift_date']));
                if ($dow >= 6) {
                    return false;
                }
            }
            return true;
        }));

        $totalHours = 0.0;
        $activeShifts = 0;

        $data = array_map(function($r) use (&$totalHours, &$activeShifts) {
            $hrs = computeEffectiveDtrHours($r);
            $totalHours += $hrs;
            $isActive = empty($r['time_out']);
            if ($isActive) $activeShifts++;

            $earlyMeta = extractEarlyLeaveMeta($r);
            $isVerifiedEarlyLeave = !empty($earlyMeta['earlyLeave']) && strtolower(trim((string)($r['teacher_status'] ?? ''))) === 'verified';
            $durationText = $isVerifiedEarlyLeave ? '8h 0m' : $r['total_duration'];
            if (!$durationText && !empty($r['time_in']) && !empty($r['time_out'])) {
                $st = strtotime("{$r['shift_date']} {$r['time_in']}");
                $et = strtotime("{$r['shift_date']} {$r['time_out']}");
                if ($et > $st) {
                    $durationText = calculateDurationText($et - $st);
                }
            }
            $rawTimeIn = trim((string)($r['time_in'] ?? ''));
            $rawTimeOut = trim((string)($r['time_out'] ?? ''));
            $isPlaceholderIn = ($rawTimeIn === '' || $rawTimeIn === '00:00:00' || $rawTimeIn === '00:00');
            $isPlaceholderOut = ($rawTimeOut === '' || $rawTimeOut === '00:00:00' || $rawTimeOut === '00:00');
            $statusLowerRow = strtolower(trim((string)($r['status'] ?? '')));
            $hasAnyClockIn = (!$isPlaceholderIn || !empty($r['am_time_in']) || !empty($r['pm_time_in']));
            $isAbsenceRow = in_array($statusLowerRow, ['absent', 'unexcused', 'excused', 'make-up duty', 'make-up completed'], true)
                || (!$hasAnyClockIn && (!empty($r['absence_reason']) || !empty($r['make_up_location']) || $statusLowerRow === 'approved'));
            $cleanTimeIn = ($isAbsenceRow || $isPlaceholderIn) ? null : $r['time_in'];
            $cleanTimeOut = ($isAbsenceRow || $isPlaceholderOut) ? null : $r['time_out'];
            $normalizedStatus = ($isAbsenceRow && $statusLowerRow === 'approved') ? 'Absent' : ucfirst($r['status'] ?? 'Present');

            return [
                'id' => (int)$r['id'],
                'studentId' => $r['student_id'] ? (int)$r['student_id'] : 1,
                'studentName' => $r['student_name'],
                'username' => $r['username'],
                'lrn' => $r['lrn'] ?? null,
                'section' => $r['section'] ?? null,
                'companyName' => $r['company_name'] ?? null,
                'teacherId' => $r['teacher_id'] ? (int)$r['teacher_id'] : null,
                'teacherUsername' => $r['teacher_username'] ?? null,
                'date' => $r['shift_date'],
                'shiftDate' => $r['shift_date'],
                'timeIn' => $cleanTimeIn,
                'timeInFormatted' => formatTime12H($cleanTimeIn),
                'timeOut' => $cleanTimeOut,
                'timeOutFormatted' => formatTime12H($cleanTimeOut),
                'amTimeIn' => $r['am_time_in'] ?? null,
                'amTimeInFormatted' => formatTime12H($r['am_time_in'] ?? null),
                'amTimeOut' => $r['am_time_out'] ?? null,
                'amTimeOutFormatted' => formatTime12H($r['am_time_out'] ?? null),
                'pmTimeIn' => $r['pm_time_in'] ?? null,
                'pmTimeInFormatted' => formatTime12H($r['pm_time_in'] ?? null),
                'pmTimeOut' => $r['pm_time_out'] ?? null,
                'pmTimeOutFormatted' => formatTime12H($r['pm_time_out'] ?? null),
                'totalDuration' => $durationText ?: ($hrs > 0 ? "{$hrs}h" : null),
                'hours' => $hrs,
                'hoursRendered' => $hrs,
                'locationIn' => $r['location_in'],
                'locationOut' => $r['location_out'],
                'verificationMethod' => $r['verification_method'] ?? 'standard',
                'supervisorStatus' => $r['supervisor_status'] ?? 'pending',
                'teacherStatus' => $r['teacher_status'] ?? 'pending',
                'schoolYear' => $r['school_year'] ?? null,
                'school_year' => $r['school_year'] ?? null,
                'semester' => $r['semester'] ?? null,
                'status' => $normalizedStatus,
                'verified' => $earlyMeta['earlyLeave']
                    ? (strtolower(trim((string)($r['teacher_status'] ?? ''))) === 'verified')
                    : (strtolower(trim((string)($r['teacher_status'] ?? ''))) === 'verified' || in_array($statusLowerRow, ['approved', 'excused', 'make-up completed', 'make-up duty'], true)),
                'remarks' => $r['remarks'] ?? '',
                'lateReason' => $r['late_reason'] ?? null,
                'late_reason' => $r['late_reason'] ?? null,
                'absenceReason' => $r['absence_reason'] ?? null,
                'absence_reason' => $r['absence_reason'] ?? null,
                'makeUpLocation' => $r['make_up_location'] ?? null,
                'make_up_location' => $r['make_up_location'] ?? null,
                'reason' => ($r['absence_reason'] ?: ($r['late_reason'] ?? null)),
                'timeoutReason' => $r['timeout_reason'] ?? null,
                'timeout_reason' => $r['timeout_reason'] ?? null,
                'earlyLeave' => $earlyMeta['earlyLeave'],
                'early_leave' => $earlyMeta['earlyLeave'] ? 1 : 0,
                'earlyLeaveReason' => $earlyMeta['earlyLeaveReason'],
                'early_leave_reason' => $earlyMeta['earlyLeaveReason'],
                'isAutoTimedOut' => (stripos($r['remarks'] ?? '', 'Auto-timed out (Forgot to Time Out') !== false),
                'needsTimeoutReason' => (stripos($r['remarks'] ?? '', 'Auto-timed out (Forgot to Time Out') !== false && empty($r['timeout_reason'])),
                'createdAt' => $r['created_at']
            ];
        }, $rows);

        $todayRecord = null;
        if ($username !== '') {
            $todayStmt = $pdo->prepare('SELECT * FROM dtr_records WHERE (username = ? OR student_name = ?) AND shift_date = ? LIMIT 1');
            $todayStmt->execute([$username, $username, $today]);
            $tRow = $todayStmt->fetch(PDO::FETCH_ASSOC);

            if ($tRow) {
                $hrs = computeEffectiveDtrHours($tRow);
                $todayEarlyMeta = extractEarlyLeaveMeta($tRow);
                $isTodayVerifiedEarly = !empty($todayEarlyMeta['earlyLeave']) && strtolower(trim((string)($tRow['teacher_status'] ?? ''))) === 'verified';
                $durationText = $isTodayVerifiedEarly ? '8h 0m' : $tRow['total_duration'];
                if (!$durationText && !empty($tRow['time_in']) && !empty($tRow['time_out'])) {
                    $st = strtotime("{$tRow['shift_date']} {$tRow['time_in']}");
                    $et = strtotime("{$tRow['shift_date']} {$tRow['time_out']}");
                    if ($et > $st) {
                        $durationText = calculateDurationText($et - $st);
                    }
                }
                $todayRecord = [
                    'id' => (int)$tRow['id'],
                    'studentId' => $tRow['student_id'] ? (int)$tRow['student_id'] : 1,
                    'studentName' => $tRow['student_name'],
                    'username' => $tRow['username'],
                    'lrn' => $tRow['lrn'] ?? null,
                    'section' => $tRow['section'] ?? null,
                    'companyName' => $tRow['company_name'] ?? null,
                    'teacherId' => $tRow['teacher_id'] ? (int)$tRow['teacher_id'] : null,
                    'teacherUsername' => $tRow['teacher_username'] ?? null,
                    'date' => $tRow['shift_date'],
                    'shiftDate' => $tRow['shift_date'],
                    'timeIn' => $tRow['time_in'],
                    'timeInFormatted' => formatTime12H($tRow['time_in']),
                    'timeOut' => $tRow['time_out'],
                    'timeOutFormatted' => formatTime12H($tRow['time_out']),
                    'amTimeIn' => $tRow['am_time_in'] ?? null,
                    'amTimeInFormatted' => formatTime12H($tRow['am_time_in'] ?? null),
                    'amTimeOut' => $tRow['am_time_out'] ?? null,
                    'amTimeOutFormatted' => formatTime12H($tRow['am_time_out'] ?? null),
                    'pmTimeIn' => $tRow['pm_time_in'] ?? null,
                    'pmTimeInFormatted' => formatTime12H($tRow['pm_time_in'] ?? null),
                    'pmTimeOut' => $tRow['pm_time_out'] ?? null,
                    'pmTimeOutFormatted' => formatTime12H($tRow['pm_time_out'] ?? null),
                    'totalDuration' => $durationText ?: ($hrs > 0 ? "{$hrs}h" : null),
                    'hours' => $hrs,
                    'hoursRendered' => $hrs,
                    'locationIn' => $tRow['location_in'],
                    'locationOut' => $tRow['location_out'],
                    'verificationMethod' => $tRow['verification_method'] ?? 'standard',
                    'supervisorStatus' => $tRow['supervisor_status'] ?? 'pending',
                    'teacherStatus' => $tRow['teacher_status'] ?? 'pending',
                    'status' => ucfirst($tRow['status'] ?? 'Present'),
                    'verified' => $todayEarlyMeta['earlyLeave']
                        ? (strtolower(trim((string)($tRow['teacher_status'] ?? ''))) === 'verified')
                        : (strtolower(trim((string)($tRow['teacher_status'] ?? ''))) === 'verified' || in_array(strtolower(trim((string)($tRow['status'] ?? ''))), ['approved', 'excused', 'make-up completed', 'make-up duty'], true)),
                    'isTimedIn' => !empty($tRow['time_in']),
                    'isTimedOut' => !empty($tRow['time_out']),
                    'remarks' => $tRow['remarks'] ?? '',
                    'lateReason' => $tRow['late_reason'] ?? null,
                    'late_reason' => $tRow['late_reason'] ?? null,
                    'reason' => $tRow['late_reason'] ?? null,
                    'timeoutReason' => $tRow['timeout_reason'] ?? null,
                    'timeout_reason' => $tRow['timeout_reason'] ?? null,
                    'earlyLeave' => $todayEarlyMeta['earlyLeave'],
                    'early_leave' => $todayEarlyMeta['earlyLeave'] ? 1 : 0,
                    'earlyLeaveReason' => $todayEarlyMeta['earlyLeaveReason'],
                    'early_leave_reason' => $todayEarlyMeta['earlyLeaveReason'],
                    'isAutoTimedOut' => (stripos($tRow['remarks'] ?? '', 'Auto-timed out (Forgot to Time Out') !== false),
                    'needsTimeoutReason' => (stripos($tRow['remarks'] ?? '', 'Auto-timed out (Forgot to Time Out') !== false && empty($tRow['timeout_reason'])),
                    'createdAt' => $tRow['created_at']
                ];
            }
        }

        $settStmt = $pdo->query('SELECT shift_start_time, shift_end_time, grace_period_minutes, late_threshold_minutes, workdays FROM system_settings ORDER BY id ASC LIMIT 1');
        $sysSettings = $settStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $shiftStart = $sysSettings['shift_start_time'] ?? '08:00:00';
        $shiftEnd = $sysSettings['shift_end_time'] ?? '17:00:00';

        jsonSuccess([
            'records' => $data,
            'summary' => [
                'totalRecords' => count($data),
                'totalHours' => round($totalHours, 2),
                'activeShifts' => $activeShifts,
                'attendanceRate' => count($data) > 0 ? round((count($data) / max(1, count($data))) * 100) : 100
            ],
            'todayRecord' => $todayRecord,
            'serverTime' => date('H:i:s'),
            'serverDate' => date('Y-m-d'),
            'serverTimestamp' => time(),
            'timezone' => 'Asia/Manila (GMT+8)',
            'shiftStartTime' => $shiftStart,
            'shiftEndTime' => $shiftEnd,
            'gracePeriodMinutes' => (int)($sysSettings['grace_period_minutes'] ?? 5),
            'lateThresholdMinutes' => (int)($sysSettings['late_threshold_minutes'] ?? 15),
            'workdays' => $sysSettings['workdays'] ?? 'Mon,Tue,Wed,Thu,Fri'
        ]);
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();

        $sessionUser = requireAuth(['student', 'teacher', 'admin']);
        $actorRole = strtolower($sessionUser['role'] ?? 'student');

        if ($actorRole === 'student') {
            $rawUsername = $sessionUser['username'] ?? '';
            $rawStudentName = $sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? '');
        } else {
            $rawUsername = trim($input['username'] ?? '');
            $rawStudentName = trim($input['studentName'] ?? ($input['student_name'] ?? ''));
        }

        if ($rawUsername === '' && $rawStudentName === '') {
            jsonError('Student username or name is required.', 400);
        }

        $studentInfo = lookupStudentDetails($pdo, $rawUsername !== '' ? $rawUsername : $rawStudentName, $rawStudentName !== '' ? $rawStudentName : $rawUsername);
        $studentId = $studentInfo['student_id'];
        $studentName = $studentInfo['student_name'] ?: $rawStudentName;
        $username = $rawUsername !== '' ? $rawUsername : ($studentInfo['username'] ?? ($studentInfo['lrn'] ?: $studentName));
        $lrn = $studentInfo['lrn'];
        $section = $studentInfo['section'];
        $companyName = !empty($input['companyName']) ? trim($input['companyName']) : $studentInfo['company_name'];
        $teacherId = $studentInfo['teacher_id'];
        $teacherUsername = $studentInfo['teacher_username'];

        $action = trim($input['action'] ?? ($_GET['action'] ?? ''));
        $isTimeOut = ($action === 'timeout' || $action === 'time_out' || !empty($input['timeOut']));
        $isExistingRecordUpdate = $isTimeOut || in_array($action, ['log_dtr_entry', 'save_dtr_day', 'submit_timeout_reason', 'submit_forgot_timeout_reason', 'record_excuse_makeup', 'excuse_absence'], true);

        if ($actorRole === 'student' && !$isExistingRecordUpdate) {
            $resolvedCompLower = strtolower(trim((string)($studentInfo['company_name'] ?? '')));
            if ($resolvedCompLower === '' || in_array($resolvedCompLower, ['not assigned', 'unassigned', 'none', 'null'], true)) {
                logAudit($pdo, $username, $studentId, 'BLOCKED_UNDEPLOYED_TIME_IN', 'attendance', null, 'failed', "Undeployed student {$username} attempted attendance recording");
                jsonError('Deployment Required: You must be deployed to an accredited partner company before logging attendance. Please contact your Work Immersion Teacher.', 403, [
                    'deploymentRequired' => true,
                    'placementStatus' => 'unassigned'
                ]);
            }

            $comp = checkStudentRequirementCompliance($pdo, $username, $studentName, (int)($sessionUser['id'] ?? 0));
            if (!$comp['compliant']) {
                jsonError('Access Restricted: You must complete and have all required immersion documents approved before logging shift attendance.', 403, [
                    'complianceGate' => true,
                    'missing' => $comp['missing']
                ]);
            }
        }

        $serverDate = date('Y-m-d');
        $serverTime = date('H:i:s');
        $serverTimeFormatted = date('g:i A');

        $shiftStartTime = '08:00:00';
        $shiftEndTime   = '17:00:00';
        $graceMinutes   = 5;
        try {
            $settStmt = $pdo->query('SELECT shift_start_time, shift_end_time, grace_period_minutes FROM system_settings ORDER BY id ASC LIMIT 1');
            if ($sett = $settStmt->fetch(PDO::FETCH_ASSOC)) {
                $shiftStartTime = $sett['shift_start_time'] ?: $shiftStartTime;
                $shiftEndTime   = $sett['shift_end_time'] ?: $shiftEndTime;
                $graceMinutes   = (int)($sett['grace_period_minutes'] ?? 5);
            }
        } catch (Throwable $e) {}

        try {
            $shiftStmt = $pdo->prepare('SELECT shift_start_time FROM student_profiles WHERE id = ? OR email = ? OR user_id = (SELECT id FROM users WHERE username = ?) LIMIT 1');
            $shiftStmt->execute([$studentId, $username, $username]);
            $sTime = $shiftStmt->fetchColumn();
            if (!empty($sTime)) {
                $shiftStartTime = $sTime;
            }
        } catch (Throwable $e) {}

        
        
        if (in_array($action, ['record_excuse_makeup', 'excuse_absence'], true)) {
            if (!in_array($actorRole, ['teacher', 'admin', 'monitor'], true)) {
                jsonError('Unauthorized: Only teachers or admins can record excused absences or make-up duties.', 403);
            }

            $shiftDate = trim($input['shiftDate'] ?? ($input['date'] ?? $serverDate));
            if ($shiftDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $shiftDate)) {
                $shiftDate = $serverDate;
            }
            $requestedStatus = trim($input['status'] ?? 'Excused');
            $allowedExcuseStatuses = ['Excused', 'Make-up Duty', 'Make-up Completed'];
            $finalStatus = in_array($requestedStatus, $allowedExcuseStatuses, true) ? $requestedStatus : 'Excused';
            $hoursRendered = max(0.0, min(80.0, round((float)($input['hoursRendered'] ?? ($input['hours_rendered'] ?? ($input['hours'] ?? 0))), 2)));
            $reason = trim($input['reason'] ?? ($input['absenceReason'] ?? 'Excused'));
            $makeUpLocation = trim($input['makeUpLocation'] ?? ($input['make_up_location'] ?? 'Host Company Site'));
            $remarks = trim($input['remarks'] ?? 'Excused / make-up verified by coordinator');

            $hPart = (int)floor($hoursRendered);
            $mPart = (int)round(($hoursRendered - $hPart) * 60);
            $durationText = "{$hPart}h {$mPart}m";

            $existingStmt = $pdo->prepare('
                SELECT id, time_in, status
                FROM dtr_records
                WHERE ((? > 0 AND student_id = ?) OR (? != "" AND LOWER(TRIM(COALESCE(username, ""))) = LOWER(TRIM(?))) OR (? != "" AND LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?))))
                  AND shift_date = ?
                  AND (time_in IS NULL OR LOWER(COALESCE(status, "")) IN ("absent", "excused", "make-up duty", "make-up completed"))
                ORDER BY id DESC LIMIT 1
            ');
            $existingStmt->execute([(int)$studentId, (int)$studentId, $username, $username, $studentName, $studentName, $shiftDate]);
            $existingRow = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if ($existingRow && (int)$existingRow['id'] > 0) {
                $savedId = (int)$existingRow['id'];
                $upd = $pdo->prepare('
                    UPDATE dtr_records
                    SET status = ?, hours_rendered = ?, total_duration = ?, teacher_status = "verified",
                        absence_reason = ?, make_up_location = ?, remarks = ?, verification_method = "coordinator"
                    WHERE id = ?
                ');
                $upd->execute([$finalStatus, $hoursRendered, $durationText, $reason, $makeUpLocation, $remarks, $savedId]);
            } else {
                $ins = $pdo->prepare('
                    INSERT INTO dtr_records (
                        student_id, student_name, username, lrn, section, company_name,
                        teacher_id, teacher_username, shift_date, time_in, time_out,
                        total_duration, hours_rendered, teacher_status, status, absence_reason, make_up_location, remarks, verification_method
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, "verified", ?, ?, ?, ?, "coordinator")
                ');
                $ins->execute([
                    $studentId, $studentName, $username, $lrn, $section, $companyName,
                    $teacherId, $teacherUsername, $shiftDate,
                    $durationText, $hoursRendered, $finalStatus, $reason, $makeUpLocation, $remarks
                ]);
                $savedId = (int)$pdo->lastInsertId();
            }

            syncStudentProfileHoursRendered($pdo, (int)$studentId, (string)$username, (string)$studentName, (string)($lrn ?? ''));
            logAudit($pdo, $sessionUser['username'] ?? $teacherUsername, (int)($sessionUser['userId'] ?? ($sessionUser['id'] ?? 0)), 'RECORD_EXCUSE_MAKEUP', 'attendance', $savedId, 'success', "{$studentName} ({$shiftDate}) {$finalStatus}: {$hoursRendered}h at {$makeUpLocation}");

            jsonSuccess([
                'id' => $savedId,
                'studentId' => $studentId,
                'studentName' => $studentName,
                'username' => $username,
                'date' => $shiftDate,
                'shiftDate' => $shiftDate,
                'status' => $finalStatus,
                'hours' => $hoursRendered,
                'hoursRendered' => $hoursRendered,
                'totalDuration' => $durationText,
                'reason' => $reason,
                'absenceReason' => $reason,
                'makeUpLocation' => $makeUpLocation,
                'verified' => true,
                'teacherStatus' => 'verified',
                'remarks' => $remarks,
                'message' => "{$finalStatus} ({$hoursRendered}h) recorded and credited."
            ]);
        }

        if ($action === 'log_dtr_entry' || $action === 'save_dtr_day') {
            $shiftDate = trim($input['shiftDate'] ?? ($input['date'] ?? $serverDate));
            $amIn = !empty($input['amTimeIn']) ? trim($input['amTimeIn']) : null;
            $amOut = !empty($input['amTimeOut']) ? trim($input['amTimeOut']) : null;
            $pmIn = !empty($input['pmTimeIn']) ? trim($input['pmTimeIn']) : null;
            $pmOut = !empty($input['pmTimeOut']) ? trim($input['pmTimeOut']) : null;

            $totalSeconds = 0;
            if ($amIn && $amOut) {
                $st = strtotime("{$shiftDate} {$amIn}");
                $et = strtotime("{$shiftDate} {$amOut}");
                if ($et > $st) $totalSeconds += ($et - $st);
            }
            if ($pmIn && $pmOut) {
                $st = strtotime("{$shiftDate} {$pmIn}");
                $et = strtotime("{$shiftDate} {$pmOut}");
                if ($et > $st) $totalSeconds += ($et - $st);
            }
            $hours = round($totalSeconds / 3600, 2);
            $timeIn = $amIn ?: ($pmIn ?: '08:00:00');
            $timeOut = $pmOut ?: ($amOut ?: '17:00:00');
            $status = ($hours > 0) ? 'Present' : 'Absent';

            $checkStmt = $pdo->prepare('SELECT id FROM dtr_records WHERE (username = ? OR student_name = ?) AND shift_date = ? LIMIT 1');
            $checkStmt->execute([$username, $studentName, $shiftDate]);
            $existingId = (int)$checkStmt->fetchColumn();

            if ($existingId > 0) {
                $stmt = $pdo->prepare('
                    UPDATE dtr_records SET
                        am_time_in = ?, am_time_out = ?, pm_time_in = ?, pm_time_out = ?,
                        time_in = ?, time_out = ?, hours_rendered = ?, status = ?
                    WHERE id = ?
                ');
                $stmt->execute([$amIn, $amOut, $pmIn, $pmOut, $timeIn, $timeOut, $hours, $status, $existingId]);
                syncStudentProfileHoursRendered($pdo, (int)$studentId, (string)$username, (string)$studentName, (string)($lrn ?? ''));
                jsonSuccess(['id' => $existingId, 'hoursRendered' => $hours, 'status' => $status, 'message' => 'DTR entry updated.']);
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO dtr_records (
                        student_id, student_name, username, lrn, section, company_name,
                        teacher_id, teacher_username,
                        shift_date, time_in, time_out, am_time_in, am_time_out, pm_time_in, pm_time_out,
                        hours_rendered, status, verification_method
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "manual"
                    )
                ');
                $stmt->execute([
                    $studentId, $studentName, $username, $lrn, $section, $companyName,
                    $teacherId, $teacherUsername,
                    $shiftDate, $timeIn, $timeOut, $amIn, $amOut, $pmIn, $pmOut, $hours, $status
                ]);
                syncStudentProfileHoursRendered($pdo, (int)$studentId, (string)$username, (string)$studentName, (string)($lrn ?? ''));
                jsonSuccess(['id' => (int)$pdo->lastInsertId(), 'hoursRendered' => $hours, 'status' => $status, 'message' => 'DTR entry recorded.']);
            }
        }

        if ($action === 'submit_timeout_reason' || $action === 'submit_forgot_timeout_reason') {
            $recId = (int)($input['recordId'] ?? ($input['id'] ?? 0));
            $reason = trim($input['reason'] ?? ($input['timeoutReason'] ?? ''));
            $shiftDate = trim($input['shiftDate'] ?? ($input['date'] ?? $serverDate));
            if ($reason === '') {
                jsonError('Please provide a reason for missing scheduled time-out.', 400);
            }
            if ($recId <= 0) {
                $fStmt = $pdo->prepare('SELECT id FROM dtr_records WHERE (username = ? OR student_name = ?) AND shift_date = ? LIMIT 1');
                $fStmt->execute([$username, $studentName, $shiftDate]);
                $recId = (int)$fStmt->fetchColumn();
            }
            if ($recId <= 0) {
                $fStmt2 = $pdo->prepare('SELECT id FROM dtr_records WHERE (username = ? OR student_name = ?) ORDER BY shift_date DESC, id DESC LIMIT 1');
                $fStmt2->execute([$username, $studentName]);
                $recId = (int)$fStmt2->fetchColumn();
            }
            if ($recId <= 0) {
                jsonError('Attendance record not found.', 404);
            }
            $upStmt = $pdo->prepare('UPDATE dtr_records SET timeout_reason = ?, remarks = CONCAT(COALESCE(remarks, ""), " | Time-Out Reason: ", ?) WHERE id = ?');
            $upStmt->execute([$reason, $reason, $recId]);
            logAudit($pdo, $username, $studentId, 'SUBMIT_TIMEOUT_REASON', 'attendance', $recId, 'success', "Student submitted reason for missing time out: {$reason}");
            jsonSuccess(['message' => 'Time-out explanation saved successfully.', 'recordId' => $recId, 'timeoutReason' => $reason]);
        }

        if ($isTimeOut) {
            if (strtolower(trim((string)($input['verificationMethod'] ?? ''))) === 'auto_timeout') {
                jsonError('Automatic time-out is disabled. Students must clock out manually.', 400);
            }
            $record = null;
            $reqRecId = (int)($input['recordId'] ?? ($input['id'] ?? 0));
            if ($reqRecId > 0) {
                $idStmt = $pdo->prepare('SELECT * FROM dtr_records WHERE id = ? AND time_out IS NULL LIMIT 1');
                $idStmt->execute([$reqRecId]);
                $cand = $idStmt->fetch(PDO::FETCH_ASSOC);
                if ($cand) {
                    $matchesActor = ($studentId && (int)$cand['student_id'] === (int)$studentId)
                        || (strcasecmp(trim((string)($cand['username'] ?? '')), trim($username)) === 0)
                        || ($studentName !== '' && strcasecmp(trim((string)($cand['student_name'] ?? '')), trim($studentName)) === 0);
                    if ($actorRole !== 'student' || $matchesActor) {
                        $record = $cand;
                    }
                }
            }

            if (!$record) {
                $stmt = $pdo->prepare('
                    SELECT * FROM dtr_records 
                    WHERE ((? > 0 AND student_id = ?) OR LOWER(TRIM(COALESCE(username, ""))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?)))
                      AND shift_date = ? AND time_out IS NULL 
                    ORDER BY created_at DESC LIMIT 1
                ');
                $stmt->execute([(int)$studentId, (int)$studentId, $username, $studentName, $serverDate]);
                $record = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$record) {
                $fallbackStmt = $pdo->prepare('
                    SELECT * FROM dtr_records 
                    WHERE ((? > 0 AND student_id = ?) OR LOWER(TRIM(COALESCE(username, ""))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?)))
                      AND time_out IS NULL 
                    ORDER BY created_at DESC LIMIT 1
                ');
                $fallbackStmt->execute([(int)$studentId, (int)$studentId, $username, $studentName]);
                $record = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$record) {
                logAudit($pdo, $username, $studentId, 'FAILED_TIME_OUT', 'attendance', null, 'failed', "No active Time In found for {$studentName}");
                jsonError('No active Time In session found. Please time in first.', 404);
            }

            $timeInStr = $record['time_in'];
            $timeInDate = $record['shift_date'];
            $timeInTimestamp = strtotime("{$timeInDate} {$timeInStr}");
            $timeOutTimestamp = strtotime("{$serverDate} {$serverTime}");

            if ($timeOutTimestamp <= $timeInTimestamp) {
                $timeOutTimestamp = $timeInTimestamp + 60;
                $serverTime = date('H:i:s', $timeOutTimestamp);
                $serverTimeFormatted = date('g:i A', $timeOutTimestamp);
            }

            // Standard daily immersion credit: 8.0 hours
            $standardDailyHours = 8.0;

            // Calculate late arrival duration vs scheduled shift start
            $shiftStartTimestamp = strtotime("{$timeInDate} {$shiftStartTime}");
            $lateSeconds = 0;
            if ($timeInTimestamp > $shiftStartTimestamp) {
                $diffLate = $timeInTimestamp - $shiftStartTimestamp;
                if ($diffLate > ($graceMinutes * 60)) {
                    $lateSeconds = $diffLate;
                }
            }
            $lateHours = round($lateSeconds / 3600, 2);

            // Cap effective time-out at scheduled shift end time (no unauthorized overtime past shift end)
            // unless the clock-in itself occurred at/after scheduled shift end (evening/make-up shift).
            $shiftEndTimestamp = strtotime("{$serverDate} {$shiftEndTime}");
            if ($timeInTimestamp >= $shiftEndTimestamp) {
                $effectiveOutTimestamp = $timeOutTimestamp;
            } else {
                $effectiveOutTimestamp = min($timeOutTimestamp, $shiftEndTimestamp);
                if ($effectiveOutTimestamp < $timeInTimestamp) {
                    $effectiveOutTimestamp = $timeInTimestamp;
                }
            }

            $elapsedSeconds = max(0, $effectiveOutTimestamp - $timeInTimestamp);

            // Deduct 1-hour lunch break (12:00 PM to 1:00 PM) if shift spanned across lunch
            $lunchStart = strtotime("{$timeInDate} 12:00:00");
            $lunchEnd   = strtotime("{$timeInDate} 13:00:00");
            if ($timeInTimestamp < $lunchStart && $effectiveOutTimestamp >= $lunchEnd) {
                $elapsedSeconds = max(0, $elapsedSeconds - 3600);
            }
            $elapsedHours = round($elapsedSeconds / 3600, 2);

            if ($timeInTimestamp >= $shiftEndTimestamp) {
                $hoursRendered = min($elapsedHours, $standardDailyHours);
            } else {
                // Deduct late hours from standard 8-hour daily credit
                // (e.g. if late 5 hours, credited hours is minus 5 hours = max 3.0 hours)
                $maxCreditedHours = max(0.0, round($standardDailyHours - $lateHours, 2));
                $hoursRendered = min($elapsedHours, $maxCreditedHours);
            }

            $diffSeconds = max(60, round($hoursRendered * 3600));
            $durationText = calculateDurationText($diffSeconds);

            $verificationMethod = trim($input['verificationMethod'] ?? 'facial_recognition');

            $amOutCol = ($serverTime < '12:30:00') ? $serverTime : ($record['am_time_out'] ?? null);
            $pmOutCol = ($serverTime >= '12:30:00') ? $serverTime : ($record['pm_time_out'] ?? null);

            $finalStatus = ($record['status'] === 'Late' || $lateHours > 0) ? 'Late' : 'Present';

            $earlyLeaveReason = trim($input['earlyLeaveReason'] ?? ($input['early_leave_reason'] ?? ''));
            $isEarlyLeave = !empty($input['earlyLeave']) || $earlyLeaveReason !== '' || ($serverTime < $shiftEndTime);
            $nextTeacherStatus = $isEarlyLeave ? 'pending' : ($record['teacher_status'] ?? 'pending');
            $nextSupervisorStatus = $isEarlyLeave ? 'pending' : ($record['supervisor_status'] ?? 'pending');
            $methodLabel = $isEarlyLeave
                ? ($verificationMethod === 'early_leave_reason' ? 'Early Leave Form' : (($verificationMethod === 'camera_fallback' || $verificationMethod === 'standard' || $verificationMethod === 'manual') ? 'Fallback' : 'Face Capture'))
                : (($verificationMethod === 'camera_fallback' || $verificationMethod === 'standard' || $verificationMethod === 'manual') ? 'Fallback' : 'Face Capture');
            $earlyNote = $earlyLeaveReason !== '' ? " | Early Leave: {$earlyLeaveReason}" : ($isEarlyLeave ? " | Early Leave" : "");
            $completedNote = " | Completed via {$methodLabel} ({$durationText}){$earlyNote}";

            $updateStmt = $pdo->prepare('
                UPDATE dtr_records 
                SET time_out = ?, am_time_out = COALESCE(?, am_time_out), pm_time_out = COALESCE(?, pm_time_out),
                    total_duration = ?, hours_rendered = ?, location_out = ?, 
                    verification_method = ?, status = ?,
                    teacher_status = ?, supervisor_status = ?,
                    early_leave = ?, early_leave_reason = COALESCE(?, early_leave_reason),
                    teacher_id = COALESCE(?, teacher_id), teacher_username = COALESCE(?, teacher_username),
                    remarks = CONCAT(COALESCE(remarks, ""), ?)
                WHERE id = ?
            ');
            $updateStmt->execute([
                $serverTime,
                $amOutCol,
                $pmOutCol,
                $durationText,
                $hoursRendered,
                $locationOut,
                $verificationMethod,
                $finalStatus,
                $nextTeacherStatus,
                $nextSupervisorStatus,
                $isEarlyLeave ? 1 : 0,
                $earlyLeaveReason !== '' ? $earlyLeaveReason : null,
                $teacherId,
                $teacherUsername,
                $completedNote,
                (int)$record['id']
            ]);

            syncStudentProfileHoursRendered($pdo, (int)($record['student_id'] ?? $studentId), (string)($record['username'] ?? $username), (string)($record['student_name'] ?? $studentName), (string)($record['lrn'] ?? ($lrn ?? '')));

            logAudit($pdo, $username, $studentId, $isEarlyLeave ? 'EARLY_LEAVE_TIME_OUT' : 'TIME_OUT', 'attendance', (int)$record['id'], 'success', "Student timed out at {$serverTimeFormatted} ({$methodLabel}, Duration: {$durationText})");

            // Dispatch Shift Completed / Early Leave notifications to Teacher and Supervisor
            $notifTitleTeacher = $isEarlyLeave ? 'Early Leave Recorded' : 'Shift Completed';
            $notifMsgTeacher = $isEarlyLeave
                ? "{$studentName} closed shift early at {$serverTimeFormatted} (Rendered: {$hoursRendered} hrs" . ($earlyLeaveReason !== '' ? ", Reason: {$earlyLeaveReason}" : '') . ") — awaiting verification."
                : "{$studentName} timed out at {$serverTimeFormatted} (Rendered: {$hoursRendered} hrs, Duration: {$durationText}).";
            if ($teacherUsername) {
                createNotification(
                    $pdo,
                    $teacherUsername,
                    'teacher',
                    $isEarlyLeave ? 'dtr_early_leave' : 'dtr_shift_completed',
                    $notifTitleTeacher,
                    $notifMsgTeacher,
                    (int)$record['id']
                );
            }
            try {
                $compForTimeout = $record['company_name'] ?? $companyName;
                $supUsers = [];
                if (!empty($compForTimeout)) {
                    $sStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (company_assignment = ? OR company_assignment LIKE ?)");
                    $sStmt->execute([$compForTimeout, "%{$compForTimeout}%"]);
                    $supUsers = $sStmt->fetchAll(PDO::FETCH_COLUMN);
                }
                if (empty($supUsers)) {
                    $supList = $pdo->query("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                    $supUsers = $supList ?: [];
                }
                foreach ($supUsers as $supUser) {
                    createNotification(
                        $pdo,
                        $supUser,
                        'supervisor',
                        $isEarlyLeave ? 'dtr_early_leave' : 'dtr_shift_completed',
                        $isEarlyLeave ? 'Intern Early Leave — Verification Required' : 'Intern Shift Completed',
                        $isEarlyLeave
                            ? "Intern {$studentName} timed out early at {$serverTimeFormatted} ({$hoursRendered} hrs rendered" . ($earlyLeaveReason !== '' ? ", Reason: {$earlyLeaveReason}" : '') . "). Awaiting verification."
                            : "Intern {$studentName} timed out at {$serverTimeFormatted} ({$hoursRendered} hrs rendered, awaiting verification).",
                        (int)$record['id']
                    );
                }
            } catch (Throwable $e) {}

            jsonSuccess([
                'id' => (int)$record['id'],
                'studentId' => $studentId,
                'studentName' => $studentName,
                'username' => $username,
                'date' => $timeInDate,
                'timeIn' => $timeInStr,
                'timeInFormatted' => formatTime12H($timeInStr),
                'timeOut' => $serverTime,
                'timeOutFormatted' => $serverTimeFormatted,
                'totalDuration' => $durationText,
                'hoursRendered' => $hoursRendered,
                'verificationMethod' => $verificationMethod,
                'teacherId' => $teacherId,
                'teacherUsername' => $teacherUsername,
                'teacherStatus' => $nextTeacherStatus,
                'supervisorStatus' => $nextSupervisorStatus,
                'verified' => $isEarlyLeave ? false : (strtolower(trim((string)$nextTeacherStatus)) === 'verified'),
                'earlyLeave' => (bool)$isEarlyLeave,
                'earlyLeaveReason' => $earlyLeaveReason !== '' ? $earlyLeaveReason : null,
                'remarks' => trim((string)($record['remarks'] ?? '') . $completedNote),
                'status' => $finalStatus,
                'message' => ($isEarlyLeave ? "Early leave recorded at {$serverTimeFormatted}." : "Time out recorded at {$serverTimeFormatted} via Face Capture.") . " Total duration: {$durationText}."
            ]);
        }

        

        $bypassShiftOut = !empty($input['bypassShiftOutCheck']);
        if ($actorRole === 'student' && !$bypassShiftOut && $serverTime < $shiftStartTime) {
            logAudit($pdo, $username, $studentId, 'BLOCKED_EARLY_TIME_IN', 'attendance', null, 'failed', "Time In attempt before shift start time ({$shiftStartTime}) at {$serverTime}");
            jsonError("Early Clock-In Closed: Scheduled shift hours begin at " . date('g:i A', strtotime($shiftStartTime)) . ". Time In is not open yet.", 403, [
                'shiftNotStarted' => true,
                'shiftStartTime' => $shiftStartTime,
                'serverTime' => $serverTime
            ]);
        }
        if ($actorRole === 'student' && !$bypassShiftOut && $serverTime > $shiftEndTime) {
            logAudit($pdo, $username, $studentId, 'BLOCKED_PAST_SHIFT_TIME_IN', 'attendance', null, 'failed', "Time In attempt past shift end time ({$shiftEndTime}) at {$serverTime}");
            jsonError("Shift Out Time Passed: Scheduled shift hours for today have ended (Shift End: " . date('g:i A', strtotime($shiftEndTime)) . "). You cannot time in after the shift out time.", 403, [
                'shiftEnded' => true,
                'shiftEndTime' => $shiftEndTime,
                'serverTime' => $serverTime
            ]);
        }

        $checkStmt = $pdo->prepare('
            SELECT id, time_in, time_out
            FROM dtr_records
            WHERE ((? > 0 AND student_id = ?) OR LOWER(TRIM(COALESCE(username, ""))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(student_name, ""))) = LOWER(TRIM(?)))
              AND shift_date = ?
            LIMIT 1
        ');
        $checkStmt->execute([(int)$studentId, (int)$studentId, $username, $studentName, $serverDate]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && !empty($existing['time_in'])) {
            logAudit($pdo, $username, $studentId, 'FAILED_TIME_IN', 'attendance', (int)$existing['id'], 'failed', "Duplicate Time In attempt on {$serverDate}");
            $dupMsg = !empty($existing['time_out'])
                ? 'Attendance completed for today: You have already timed in and timed out.'
                : 'You have already timed in today.';
            jsonError($dupMsg, 400);
        }

        // Check if student was created today or is brand new (zero prior attendance records)
        $isCreatedToday = false;
        try {
            $uCreatedStmt = $pdo->prepare('SELECT created_at FROM users WHERE username = ? OR id = ? LIMIT 1');
            $uCreatedStmt->execute([$username, (int)$studentId]);
            $uCreated = $uCreatedStmt->fetchColumn();
            if (!empty($uCreated)) {
                $isCreatedToday = (date('Y-m-d', strtotime($uCreated)) === $serverDate);
            }
        } catch (Throwable $e) {}

        $hasPriorRecords = false;
        try {
            $attCountStmt = $pdo->prepare('SELECT COUNT(*) FROM dtr_records WHERE (username = ? OR student_id = ?) AND shift_date < ?');
            $attCountStmt->execute([$username, (int)$studentId, $serverDate]);
            $hasPriorRecords = ((int)$attCountStmt->fetchColumn() > 0);
        } catch (Throwable $e) {}

        $graceThreshold = date('H:i:s', strtotime("{$serverDate} {$shiftStartTime}") + ($graceMinutes * 60));
        
        $status = ($serverTime <= $graceThreshold) ? 'Present' : 'Late';

        $verificationMethod = trim($input['verificationMethod'] ?? 'facial_recognition');

        $lateReason = null;
        try {
            $lrStmt = $pdo->prepare('SELECT reason FROM late_time_in_reasons WHERE (student_id = ? OR username = ?) AND shift_date = ? ORDER BY id DESC LIMIT 1');
            $lrStmt->execute([$studentId, $username, $serverDate]);
            $lrRow = $lrStmt->fetch(PDO::FETCH_ASSOC);
            if ($lrRow && !empty($lrRow['reason'])) {
                $lateReason = $lrRow['reason'];
            }
        } catch (Throwable $e) {}

        if (!$lateReason && !empty($input['lateReason'])) {
            $lateReason = trim($input['lateReason']);
        }

        $lateThreshold = date('H:i:s', strtotime("{$serverDate} {$shiftStartTime}") + (15 * 60));
        if ($actorRole === 'student' && $serverTime >= $lateThreshold && empty($lateReason)) {
            jsonError('Late Time-In: You are clocking in at or past 8:15 AM. A written explanation for tardiness is required before time in.', 422, [
                'lateReasonRequired' => true,
                'minutesLate' => (int)round((strtotime($serverTime) - strtotime($shiftStartTime)) / 60)
            ]);
        }

        $syncId = trim($input['syncId'] ?? ($input['sync_id'] ?? ''));
        $photoData = trim($input['photoData'] ?? ($input['photo_data'] ?? ($input['facePhoto'] ?? '')));

        if ($syncId !== '') {
            $syncCheck = $pdo->prepare('SELECT * FROM dtr_records WHERE sync_id = ? LIMIT 1');
            $syncCheck->execute([$syncId]);
            $syncExisting = $syncCheck->fetch(PDO::FETCH_ASSOC);
            if ($syncExisting) {
                jsonSuccess([
                    'id' => (int)$syncExisting['id'],
                    'studentId' => (int)$syncExisting['student_id'],
                    'studentName' => $syncExisting['student_name'],
                    'username' => $syncExisting['username'],
                    'date' => $syncExisting['shift_date'],
                    'timeIn' => $syncExisting['time_in'],
                    'timeOut' => $syncExisting['time_out'],
                    'status' => $syncExisting['status'],
                    'alreadySynced' => true
                ]);
            }
        }

        $locationIn = trim($input['locationIn'] ?? ($input['location_in'] ?? ($input['location'] ?? 'Tagoloan SHS')));
        $amInCol = ($serverTime < '12:00:00') ? $serverTime : null;
        $pmInCol = ($serverTime >= '12:00:00') ? $serverTime : null;

        $insertStmt = $pdo->prepare(
            'INSERT INTO dtr_records (student_id, student_name, username, lrn, section, company_name, teacher_id, teacher_username, shift_date, time_in, time_out, am_time_in, pm_time_in, total_duration, hours_rendered, location_in, verification_method, status, teacher_status, supervisor_status, remarks, late_reason, sync_id, photo_data)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, NULL, 0.00, ?, ?, ?, "pending", "pending", ?, ?, ?, ?)'
        );
        $insertStmt->execute([
            $studentId,
            $studentName,
            $username,
            $lrn,
            $section,
            $companyName,
            $teacherId,
            $teacherUsername,
            $serverDate,
            $serverTime,
            $amInCol,
            $pmInCol,
            $locationIn,
            $verificationMethod,
            $status,
            "Shift started ({$status}) via Face Capture",
            $lateReason,
            $syncId !== '' ? $syncId : null,
            $photoData !== '' ? $photoData : null
        ]);
        $id = (int)$pdo->lastInsertId();

        logAudit($pdo, $username, $studentId, 'TIME_IN', 'attendance', $id, 'success', "Student timed in at {$serverTimeFormatted} via Face Capture Facial Recognition (Status: {$status})");

        if ($teacherUsername) {
            createNotification(
                $pdo,
                $teacherUsername,
                'teacher',
                'attendance_submitted',
                'Attendance Logged',
                "{$studentName} timed in at {$serverTimeFormatted} via Face Capture (Status: {$status}).",
                $id
            );
        }

        // Notify assigned host company supervisor on time-in
        try {
            $supUsers = [];
            if (!empty($companyName)) {
                $sStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (company_assignment = ? OR company_assignment LIKE ?)");
                $sStmt->execute([$companyName, "%{$companyName}%"]);
                $supUsers = $sStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            if (empty($supUsers)) {
                $supList = $pdo->query("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                $supUsers = $supList ?: [];
            }
            foreach ($supUsers as $supUser) {
                createNotification(
                    $pdo,
                    $supUser,
                    'supervisor',
                    'attendance_logged',
                    'Intern Timed In',
                    "Intern {$studentName} timed in at {$serverTimeFormatted} via Face Capture (Status: {$status}).",
                    $id
                );
            }
        } catch (Throwable $e) {}

        jsonSuccess([
            'id' => $id,
            'studentId' => $studentId,
            'studentName' => $studentName,
            'username' => $username,
            'lrn' => $lrn,
            'section' => $section,
            'companyName' => $companyName,
            'teacherId' => $teacherId,
            'teacherUsername' => $teacherUsername,
            'date' => $serverDate,
            'timeIn' => $serverTime,
            'timeInFormatted' => $serverTimeFormatted,
            'timeOut' => null,
            'timeOutFormatted' => null,
            'totalDuration' => null,
            'hoursRendered' => 0.00,
            'verificationMethod' => $verificationMethod,
            'lateReason' => $lateReason,
            'status' => $status,
            'message' => "Time in recorded at {$serverTimeFormatted} via Face Capture. Status: {$status}."
        ]);
    }

    
    
    if ($method === 'PUT' || $method === 'PATCH') {
        $actor = requireAuth(['teacher', 'admin']);
        $input = getJsonInput();
        $id = (int)($input['id'] ?? $_GET['id'] ?? 0);

        if ($id <= 0) {
            jsonError('Record ID is required.', 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM dtr_records WHERE id = ?');
        $stmt->execute([$id]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            jsonError('Attendance record not found.', 404);
        }

        $teacherStatus = $input['teacherStatus'] ?? $input['teacher_status'] ?? null;
        $supervisorStatus = $input['supervisorStatus'] ?? $input['supervisor_status'] ?? null;
        $status = $input['status'] ?? null;
        $remarks = $input['remarks'] ?? null;
        $hoursInput = $input['hoursRendered'] ?? ($input['hours_rendered'] ?? ($input['hours'] ?? null));
        $makeUpLocInput = $input['makeUpLocation'] ?? ($input['make_up_location'] ?? null);
        $absenceReasonInput = $input['absenceReason'] ?? ($input['absence_reason'] ?? ($input['reason'] ?? null));

        $updates = [];
        $params = [];

        $existingStatusLower = strtolower(trim((string)($record['status'] ?? '')));
        $existingTimeIn = trim((string)($record['time_in'] ?? ''));
        $existingHasRealIn = ($existingTimeIn !== '' && $existingTimeIn !== '00:00:00' && $existingTimeIn !== '00:00')
            || !empty($record['am_time_in']) || !empty($record['pm_time_in']);
        $isExistingAbsence = in_array($existingStatusLower, ['absent', 'unexcused', 'excused', 'make-up duty', 'make-up completed'], true)
            || !$existingHasRealIn;
        $existingEarlyMeta = extractEarlyLeaveMeta($record);
        $isExistingEarlyLeave = !empty($existingEarlyMeta['earlyLeave']) && !$isExistingAbsence;
        $teacherStatusLower = strtolower(trim((string)($teacherStatus ?? '')));
        $verifyingEarlyLeave = $isExistingEarlyLeave && ($teacherStatusLower === 'verified');

        if ($isExistingEarlyLeave) {
            if (empty($record['early_leave'])) {
                $updates[] = 'early_leave = 1';
            }
            if (!empty($existingEarlyMeta['earlyLeaveReason']) && trim((string)($record['early_leave_reason'] ?? '')) === '') {
                $updates[] = 'early_leave_reason = ?';
                $params[] = $existingEarlyMeta['earlyLeaveReason'];
            }
        }
        if ($verifyingEarlyLeave && ($hoursInput === null || !is_numeric($hoursInput) || (float)$hoursInput < 8.0)) {
            $hoursInput = 8.0;
        }

        if ($teacherStatus !== null) {
            $updates[] = 'teacher_status = ?';
            $params[] = $teacherStatus;
        }
        if ($supervisorStatus !== null) {
            $updates[] = 'supervisor_status = ?';
            $params[] = $supervisorStatus;
        }
        if ($status !== null) {
            $reqStatusLower = strtolower(trim((string)$status));
            if ($isExistingAbsence && in_array($reqStatusLower, ['approved', 'present'], true)) {
                $status = 'Absent';
            }
            $updates[] = 'status = ?';
            $params[] = ucfirst($status);
        }
        if ($isExistingAbsence && ($existingTimeIn === '00:00:00' || $existingTimeIn === '00:00')) {
            $updates[] = 'time_in = NULL';
            $updates[] = 'time_out = NULL';
        }
        if ($remarks !== null) {
            $updates[] = 'remarks = ?';
            $params[] = $remarks;
        }
        $updatedHoursRendered = null;
        $updatedTotalDuration = null;
        if ($hoursInput !== null && is_numeric($hoursInput)) {
            $parsedHrs = max(0.0, min(80.0, round((float)$hoursInput, 2)));
            $hPart = (int)floor($parsedHrs);
            $mPart = (int)round(($parsedHrs - $hPart) * 60);
            if ($mPart >= 60) {
                $hPart += 1;
                $mPart = 0;
            }
            $updatedHoursRendered = $parsedHrs;
            $updatedTotalDuration = "{$hPart}h {$mPart}m";
            $updates[] = 'hours_rendered = ?';
            $params[] = $parsedHrs;
            $updates[] = 'total_duration = ?';
            $params[] = $updatedTotalDuration;
        }
        if ($makeUpLocInput !== null) {
            $updates[] = 'make_up_location = ?';
            $params[] = trim((string)$makeUpLocInput);
        }
        if ($absenceReasonInput !== null) {
            $updates[] = 'absence_reason = ?';
            $params[] = trim((string)$absenceReasonInput);
        }

        if (empty($updates)) {
            jsonError('No valid fields to update.');
        }

        $params[] = $id;
        $sql = 'UPDATE dtr_records SET ' . implode(', ', $updates) . ' WHERE id = ?';
        $updateStmt = $pdo->prepare($sql);
        $updateStmt->execute($params);

        syncStudentProfileHoursRendered($pdo, (int)($record['student_id'] ?? 0), (string)($record['username'] ?? ''), (string)($record['student_name'] ?? ''), (string)($record['lrn'] ?? ''));

        logAudit($pdo, $actor['username'], (int)($actor['userId'] ?? ($actor['id'] ?? 0)), 'UPDATE_DTR', 'attendance', $id, 'success', "Attendance record #{$id} updated by {$actor['username']}");

        $studentTarget = $record['username'] ?? '';
        if ($studentTarget !== '') {
            $isFlagged = ($teacherStatus === 'flagged' || $supervisorStatus === 'flagged' || strtolower($status ?? '') === 'flagged');
            $verTitle = $isFlagged ? 'Attendance Flagged' : 'Attendance Verified';
            $verMsg = $verifyingEarlyLeave
                ? "Your early leave for {$record['shift_date']} was verified and credited as 8 hours." . ($remarks ? " Remarks: {$remarks}" : "")
                : "Your attendance for {$record['shift_date']} was reviewed" . ($teacherStatus ? " (Teacher: {$teacherStatus})" : "") . ($supervisorStatus ? " (Supervisor: {$supervisorStatus})" : "") . ($remarks ? ". Remarks: {$remarks}" : ".");
            createNotification(
                $pdo,
                $studentTarget,
                'student',
                'attendance_reviewed',
                $verTitle,
                $verMsg,
                $id
            );
        }

        if ($teacherStatus === 'verified' || strtolower($status ?? '') === 'approved') {
            logActivity($pdo, $actor['username'], 'teacher', 'dtr_shift_approved', 'DTR shift approved', "Shift for {$record['student_name']} on {$record['shift_date']} verified", $id);
        }

        $finalTeacherStatus = $teacherStatus ?? ($record['teacher_status'] ?? 'pending');
        $finalSupervisorStatus = $supervisorStatus ?? ($record['supervisor_status'] ?? 'pending');
        $finalStatus = $status !== null ? ucfirst($status) : ($record['status'] ?? 'Present');
        $finalStatusLower = strtolower(trim((string)$finalStatus));
        $finalTeacherLower = strtolower(trim((string)$finalTeacherStatus));
        $finalHours = $updatedHoursRendered !== null
            ? $updatedHoursRendered
            : ($verifyingEarlyLeave ? 8.0 : computeEffectiveDtrHours($record));
        $finalDuration = $updatedTotalDuration ?? ($verifyingEarlyLeave ? '8h 0m' : ($record['total_duration'] ?? null));
        $finalVerified = $isExistingEarlyLeave
            ? ($finalTeacherLower === 'verified')
            : ($finalTeacherLower === 'verified' || in_array($finalStatusLower, ['approved', 'excused', 'make-up completed', 'make-up duty'], true));

        jsonSuccess([
            'id' => $id,
            'updated' => true,
            'teacherStatus' => $finalTeacherStatus,
            'supervisorStatus' => $finalSupervisorStatus,
            'status' => $finalStatus,
            'hoursRendered' => $finalHours,
            'hours' => $finalHours,
            'totalDuration' => $finalDuration,
            'verified' => $finalVerified,
            'message' => 'Attendance record updated successfully.'
        ]);
    }

    jsonError('Method not allowed.', 405);

} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not configured. Run setup.', 503);
    }
    handleDatabaseException($e, 'DTR operation failed');
} catch (Throwable $e) {
    jsonError('Server error: ' . $e->getMessage(), 500);
}
