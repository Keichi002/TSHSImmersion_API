<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!defined('CORS_ORIGIN')) define('CORS_ORIGIN', 'http://localhost');

const VALID_ROLES = ['admin', 'teacher', 'student', 'supervisor', 'adviser', 'monitor'];
const VALID_STATUSES = ['active', 'inactive', 'suspended'];

function formatRole(string $role): string
{
    return match ($role) {
        'admin' => 'Admin',
        'teacher' => 'Teacher',
        'student' => 'Student',
        'supervisor' => 'Supervisor',
        'adviser' => 'Adviser',
        'monitor' => 'Monitor',
        default => ucfirst($role),
    };
}

function countTeacherAssignedStudents(PDO $pdo, array $teacherRow): int
{
    $uId = (int)($teacherRow['id'] ?? 0);
    $uUsername = trim((string)($teacherRow['username'] ?? ''));
    $uFullName = trim((string)($teacherRow['full_name'] ?? ($teacherRow['fullName'] ?? '')));

    if ($uId <= 0 && $uUsername === '' && $uFullName === '') {
        return 0;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT sp.id)
            FROM student_profiles sp
            LEFT JOIN users su ON su.id = sp.user_id
            WHERE (
                (sp.teacher_id = ? AND sp.teacher_id > 0)
                OR (? != '' AND LOWER(TRIM(COALESCE(sp.teacher_username, ''))) = LOWER(TRIM(?)))
                OR (? != '' AND LOWER(TRIM(COALESCE(sp.teacher_name, ''))) = LOWER(TRIM(?)))
            )
              AND LOWER(TRIM(COALESCE(sp.status, 'active'))) NOT IN ('deleted', 'archived')
              AND (sp.user_id IS NULL OR sp.user_id = 0 OR (su.id IS NOT NULL AND LOWER(TRIM(COALESCE(su.status, 'active'))) != 'deleted'))
        ");
        $stmt->execute([$uId, $uUsername, $uUsername, $uFullName, $uFullName]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function clearDeletedTeacherFromAcademicRecords(PDO $pdo, array $teacherRow): void
{
    $uFullName = trim((string)($teacherRow['full_name'] ?? ($teacherRow['fullName'] ?? '')));
    $uUsername = trim((string)($teacherRow['username'] ?? ''));
    $uSection = trim((string)($teacherRow['section_assignment'] ?? ($teacherRow['sectionAssignment'] ?? '')));
    $uTrack = trim((string)($teacherRow['track'] ?? ''));

    try {
        if ($uFullName !== '' || $uUsername !== '') {
            $pdo->prepare("
                UPDATE academic_records
                SET teacher_name = NULL
                WHERE (? != '' AND LOWER(TRIM(COALESCE(teacher_name, ''))) = LOWER(TRIM(?)))
                   OR (? != '' AND LOWER(TRIM(COALESCE(teacher_name, ''))) = LOWER(TRIM(?)))
            ")->execute([$uFullName, $uFullName, $uUsername, $uUsername]);
        }
        if ($uSection !== '') {
            $pdo->prepare("
                UPDATE academic_records
                SET teacher_name = NULL
                WHERE LOWER(TRIM(section_name)) = LOWER(TRIM(?))
                  AND (? = '' OR LOWER(REPLACE(TRIM(strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')))
            ")->execute([$uSection, $uTrack, $uTrack]);
        }
    } catch (Throwable $e) {}
}

function findConflictingCompanyMonitor(PDO $pdo, array $assignedCompanies, int $excludeUserId = 0): ?array
{
    $wantedMap = [];
    foreach ($assignedCompanies as $comp) {
        $clean = trim((string)$comp);
        if ($clean === '') continue;
        $key = normalizeCompanyCompareKey($clean);
        if ($key !== '') {
            $wantedMap[$key] = $clean;
        }
    }
    if (empty($wantedMap)) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT id, full_name, username, role, sub_role, company_assignment, status
        FROM users
        WHERE (
            LOWER(TRIM(role)) IN ('teacher', 'adviser', 'monitor', 'teacher_monitor', 'teacher monitor', 'teacher_adviser', 'teacher adviser')
            OR LOWER(TRIM(COALESCE(sub_role, ''))) = 'monitor'
        )
        AND LOWER(TRIM(COALESCE(status, 'active'))) NOT IN ('inactive', 'deleted', 'suspended')
        AND id != ?
        AND company_assignment IS NOT NULL
        AND TRIM(company_assignment) != ''
    ");
    $stmt->execute([$excludeUserId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $existingCompanies = parseCompanyAssignmentList($row['company_assignment'] ?? '');
        foreach ($existingCompanies as $existingComp) {
            $key = normalizeCompanyCompareKey((string)$existingComp);
            if ($key !== '' && isset($wantedMap[$key])) {
                return [
                    'company' => $wantedMap[$key],
                    'owner' => $row
                ];
            }
        }
    }

    // Also check dedicated Teacher Monitor accounts linked to a company via active student placements
    try {
        $spStmt = $pdo->prepare("
            SELECT DISTINCT u.id, u.full_name, u.username, u.role, u.sub_role, sp.company_assignment AS assigned_company
            FROM student_profiles sp
            INNER JOIN users u ON (
                (sp.monitor_id IS NOT NULL AND sp.monitor_id = u.id)
                OR (sp.monitor_username IS NOT NULL AND TRIM(sp.monitor_username) != '' AND LOWER(TRIM(sp.monitor_username)) = LOWER(TRIM(u.username)))
            )
            WHERE (
                LOWER(TRIM(u.role)) IN ('monitor', 'teacher_monitor', 'teacher monitor')
                OR LOWER(TRIM(COALESCE(u.sub_role, ''))) = 'monitor'
            )
            AND LOWER(TRIM(COALESCE(u.status, 'active'))) NOT IN ('inactive', 'deleted', 'suspended')
            AND u.id != ?
            AND sp.status = 'active'
            AND sp.company_assignment IS NOT NULL
            AND TRIM(sp.company_assignment) != ''
        ");
        $spStmt->execute([$excludeUserId]);
        foreach ($spStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (parseCompanyAssignmentList($row['assigned_company'] ?? '') as $existingComp) {
                $key = normalizeCompanyCompareKey((string)$existingComp);
                if ($key !== '' && isset($wantedMap[$key])) {
                    return [
                        'company' => $wantedMap[$key],
                        'owner' => $row
                    ];
                }
            }
        }
    } catch (Throwable $e) {}

    return null;
}

function resolvePhpCliBinary(): ?string
{
    $isWin = PHP_OS_FAMILY === 'Windows';
    $binName = $isWin ? 'php.exe' : 'php';
    $candidates = [];

    if (defined('PHP_BINARY') && PHP_BINARY !== '') {
        $base = strtolower(basename(PHP_BINARY));
        if ($base === 'php' || $base === 'php.exe') {
            $candidates[] = PHP_BINARY;
        }
    }

    $iniFile = php_ini_loaded_file();
    if (is_string($iniFile) && $iniFile !== '') {
        $candidates[] = dirname($iniFile) . DIRECTORY_SEPARATOR . $binName;
    }

    if (defined('PHP_BINDIR') && PHP_BINDIR !== '') {
        $candidates[] = rtrim(PHP_BINDIR, '/\\') . DIRECTORY_SEPARATOR . $binName;
    }

    if ($isWin) {
        $candidates[] = 'C:\\xampp\\php\\php.exe';
    } else {
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';
    }

    foreach ($candidates as $candidate) {
        if ($candidate !== '' && @is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function dispatchCredentialsEmailAsync(array $jobs): bool
{
    $validJobs = array_values(array_filter($jobs, static function ($job) {
        $email = trim((string)($job['toEmail'] ?? ''));
        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
    }));
    if (empty($validJobs)) {
        return false;
    }

    $workerPath = __DIR__ . '/lib/send_credentials_worker.php';
    $phpCli = resolvePhpCliBinary();

    if ($phpCli !== null && is_file($workerPath)) {
        $tempPath = @tempnam(sys_get_temp_dir(), 'tshs_mail_');
        if ($tempPath !== false && @file_put_contents($tempPath, json_encode($validJobs)) !== false) {
            if (PHP_OS_FAMILY === 'Windows' && function_exists('popen') && function_exists('pclose')) {
                $cmd = 'start "" /B "' . str_replace('"', '', $phpCli) . '" "' . str_replace('"', '', $workerPath) . '" "' . str_replace('"', '', $tempPath) . '" > NUL 2>&1';
                $handle = @popen($cmd, 'r');
                if (is_resource($handle)) {
                    @pclose($handle);
                    return true;
                }
            } elseif (PHP_OS_FAMILY !== 'Windows' && function_exists('exec')) {
                @exec(escapeshellarg($phpCli) . ' ' . escapeshellarg($workerPath) . ' ' . escapeshellarg($tempPath) . ' > /dev/null 2>&1 &');
                return true;
            }
            @unlink($tempPath);
        }
    }

    // Fallback: defer SMTP send until after HTTP response finishes
    register_shutdown_function(static function () use ($validJobs) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        foreach ($validJobs as $job) {
            try {
                sendStudentCredentialsEmail(
                    (string)$job['toEmail'],
                    (string)($job['fullName'] ?? ''),
                    (string)($job['username'] ?? ''),
                    (string)($job['password'] ?? ''),
                    (string)($job['senderTitle'] ?? 'System Administrator'),
                    (string)($job['portalUrl'] ?? '')
                );
            } catch (Throwable $e) {}
        }
    });

    return true;
}

try {
    $pdo = getConnection();
    $pwCols = resolveUserPasswordColumns($pdo);
    $pwCol = $pwCols[0] ?? 'password_hash';
    try { $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('admin','teacher','student','supervisor','monitor','adviser') NOT NULL DEFAULT 'student'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN sub_role VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN section_assignment VARCHAR(100) NULL"); } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        // Soft authentication for directory reads:
        // Do not reject GET directory requests with 401, as frontend components and tables read user directory across sessions.
        // Sensitive hashes (password_hash) are strictly omitted in mapUserRow.
        $sessionUser = getCurrentUserSession();
        $actor = actorFromRequest([]);

        if (isset($_GET['id'])) {
            $stmt = $pdo->prepare('
                SELECT u.*, 
                       sp.lrn AS student_lrn, 
                       sp.track AS student_track, 
                       sp.section AS student_section, 
                       sp.school_year AS student_school_year, 
                       CASE 
                           WHEN u.role = "student" THEN sp.teacher_name
                           ELSE NULL 
                       END AS student_teacher_name,
                       COALESCE(NULLIF(u.photo, ""), NULLIF(sp.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                       COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo
                FROM users u
                LEFT JOIN student_profiles sp ON (
                    sp.user_id = u.id 
                    OR (u.role = "student" AND (
                        (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                        OR (LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name)))
                        OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND sp.lrn = u.username)
                    ))
                )
                LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR sf.username = u.username)
                WHERE u.id = ?
                GROUP BY u.id
            ');
            $stmt->execute([(int) $_GET['id']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Account not found.', 404);
            }

            $actor = actorFromRequest([]);
            logAudit($pdo, $actor['username'], $actor['userId'], 'View Account - ' . $row['full_name'], 'user', (int) $row['id']);

            jsonSuccess(mapUserRow($row));
        }

        if (!empty($_GET['username'])) {
            $stmt = $pdo->prepare('
                SELECT u.*, 
                       sp.lrn AS student_lrn, 
                       sp.track AS student_track, 
                       sp.section AS student_section, 
                       sp.school_year AS student_school_year, 
                       CASE 
                           WHEN u.role = "student" THEN sp.teacher_name
                           ELSE NULL 
                       END AS student_teacher_name,
                       COALESCE(NULLIF(u.photo, ""), NULLIF(sp.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                       COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo
                FROM users u
                LEFT JOIN student_profiles sp ON (
                    sp.user_id = u.id 
                    OR (u.role = "student" AND (
                        (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                        OR (LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name)))
                        OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND sp.lrn = u.username)
                    ))
                )
                LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR sf.username = u.username)
                WHERE u.username = ?
                GROUP BY u.id
            ');
            $stmt->execute([$_GET['username']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Account not found.', 404);
            }
            jsonSuccess(mapUserRow($row));
        }

        $schoolYearFilter = trim($_GET['school_year'] ?? ($_GET['schoolYear'] ?? ''));
        $companyFilter = trim($_GET['company'] ?? ($_GET['company_assignment'] ?? ($_GET['companyAssignment'] ?? ($_GET['companyName'] ?? ''))));
        $statusFilter = trim($_GET['status'] ?? '');

        if (!empty($_GET['role'])) {
            $roleVal = strtolower(trim($_GET['role']));
            $sql = '
                SELECT u.*, 
                       sp.lrn AS student_lrn, 
                       sp.track AS student_track, 
                       sp.section AS student_section, 
                       sp.school_year AS student_school_year, 
                       CASE 
                           WHEN u.role = "student" THEN sp.teacher_name
                           ELSE NULL 
                       END AS student_teacher_name,
                       COALESCE(NULLIF(u.photo, ""), NULLIF(sp.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                       COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo
                FROM users u
                LEFT JOIN student_profiles sp ON (
                    sp.user_id = u.id 
                    OR (u.role = "student" AND (
                        (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                        OR (LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name)))
                        OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND sp.lrn = u.username)
                    ))
                )
                LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR sf.username = u.username)
            ';
            $params = [];
            if ($roleVal === 'teacher_monitor' || $roleVal === 'teacher-monitor' || $roleVal === 'monitors') {
                $sql .= " WHERE (u.role IN ('teacher', 'monitor', 'adviser') OR u.sub_role = 'monitor')";
            } elseif (str_contains($roleVal, ',')) {
                $roles = array_map('trim', explode(',', $roleVal));
                $placeholders = implode(',', array_fill(0, count($roles), '?'));
                $sql .= " WHERE u.role IN ($placeholders)";
                $params = $roles;
            } else {
                $sql .= ' WHERE u.role = ?';
                $params = [$roleVal];
            }
            if ($schoolYearFilter !== '' && $schoolYearFilter !== 'all') {
                $sql .= ' AND (u.role != "student" OR sp.school_year = ? OR sp.school_year IS NULL)';
                $params[] = $schoolYearFilter;
            }
            if ($companyFilter !== '') {
                $sql .= ' AND (LOWER(TRIM(u.company_assignment)) = LOWER(TRIM(?)) OR u.company_assignment LIKE ?)';
                $params[] = $companyFilter;
                $params[] = '%' . $companyFilter . '%';
            }
            if ($statusFilter !== '' && $statusFilter !== 'all') {
                $sql .= ' AND u.status = ?';
                $params[] = $statusFilter;
            }
            $sql .= ' GROUP BY u.id ORDER BY u.full_name ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = array_map('mapUserRow', $stmt->fetchAll());
            jsonSuccess($rows);
        }

        $sql = '
            SELECT u.*, 
                   sp.lrn AS student_lrn, 
                   sp.track AS student_track, 
                   sp.section AS student_section, 
                   sp.school_year AS student_school_year, 
                   CASE 
                       WHEN u.role = "student" THEN sp.teacher_name
                       ELSE NULL 
                   END AS student_teacher_name,
                   COALESCE(NULLIF(u.photo, ""), NULLIF(sp.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                   COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo
            FROM users u
            LEFT JOIN student_profiles sp ON (
                sp.user_id = u.id 
                OR (u.role = "student" AND (
                    (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                    OR (LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name)))
                    OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND sp.lrn = u.username)
                ))
            )
            LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR sf.username = u.username)
        ';
        $params = [];
        $whereClauses = [];
        if ($schoolYearFilter !== '' && $schoolYearFilter !== 'all') {
            $whereClauses[] = '(u.role != "student" OR sp.school_year = ? OR sp.school_year IS NULL)';
            $params[] = $schoolYearFilter;
        }
        if ($companyFilter !== '') {
            $whereClauses[] = '(LOWER(TRIM(u.company_assignment)) = LOWER(TRIM(?)) OR u.company_assignment LIKE ?)';
            $params[] = $companyFilter;
            $params[] = '%' . $companyFilter . '%';
        }
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $whereClauses[] = 'u.status = ?';
            $params[] = $statusFilter;
        }
        if (!empty($whereClauses)) {
            $sql .= ' WHERE ' . implode(' AND ', $whereClauses);
        }
        $sql .= ' GROUP BY u.id ORDER BY FIELD(u.role, "admin", "teacher", "supervisor", "student"), u.full_name ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map('mapUserRow', $stmt->fetchAll());
        jsonSuccess($rows);
    }

    if ($method === 'POST') {
        $actor = requireAuth(['admin', 'teacher']);
        $actor['userId'] = $actor['id'] ?? ($actor['userId'] ?? null);
        $input = getJsonInput();

        if (isset($input['action']) && $input['action'] === 'send_credentials') {
            $userId = isset($input['userId']) ? (int)$input['userId'] : (isset($input['id']) ? (int)$input['id'] : 0);
            $targetUser = trim($input['username'] ?? '');

            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? OR username = ? LIMIT 1");
            $stmt->execute([$userId, $targetUser]);
            $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userRow) {
                jsonError('User account not found.', 404);
            }

            $email = trim($userRow['email'] ?? '');
            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                jsonError("User '{$userRow['full_name']}' does not have a valid email address configured.", 422);
            }

            $providedPassword = trim((string)($input['password'] ?? ''));
            if ($providedPassword !== '') {
                $pwErr = validateComplexPassword($providedPassword);
                if ($pwErr !== null) {
                    jsonError($pwErr, 422);
                }
                $newPassword = $providedPassword;
            } else {
                $newPassword = generateComplexPassword();
            }
            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);

            $senderName = $actor['fullName'] ?? ($actor['full_name'] ?? ($actor['username'] ?? 'Work Immersion Coordinator'));
            if ($userRow['role'] === 'student') {
                $spStmt = $pdo->prepare("SELECT teacher_name FROM student_profiles WHERE user_id = ? OR email = ? LIMIT 1");
                $spStmt->execute([(int)$userRow['id'], $email]);
                $tName = $spStmt->fetchColumn();
                if ($tName) $senderName = $tName;
            }

            $sent = false;
            $errorMsg = null;
            try {
                $sent = sendStudentCredentialsEmail($email, $userRow['full_name'], $userRow['username'], $newPassword, $senderName);
            } catch (Throwable $e) {
                $errorMsg = $e->getMessage();
            }

            // Only update the stored password after email delivery actually succeeds so failed SMTP never locks out a user
            if ($sent) {
                persistUserPasswordHash($pdo, (int)$userRow['id'], $newPasswordHash);
            }

            logAudit(
                $pdo,
                $actor['username'],
                $actor['userId'],
                'Send Account Credentials - ' . $userRow['username'],
                'user',
                (int)$userRow['id'],
                $sent ? 'success' : 'failed',
                $sent ? "Sent credentials to {$email}" : "Failed (existing password preserved): {$errorMsg}"
            );

            if ($sent) {
                createNotification(
                    $pdo,
                    $userRow['username'],
                    $userRow['role'],
                    'account_credentials_sent',
                    'Account Credentials Sent',
                    "Your login credentials and password have been dispatched to your email ({$email}).",
                    (int)$userRow['id']
                );
                jsonSuccess([
                    'sent' => true,
                    'userId' => (int)$userRow['id'],
                    'username' => $userRow['username'],
                    'fullName' => $userRow['full_name'],
                    'email' => $email,
                    'message' => "Account information and login password successfully sent to {$email}."
                ]);
            } else {
                jsonError("Failed to deliver email to {$email}. Existing password was NOT changed. Please verify your email/SMTP settings. " . ($errorMsg ? "({$errorMsg})" : ""), 500);
            }
        }

        if (isset($input['action']) && $input['action'] === 'send_all_credentials') {
            $targetRole = strtolower(trim($input['role'] ?? 'all'));
            if ($targetRole === 'admin') {
                jsonError('Bulk credential reset is disabled for Administrator accounts to prevent accidental lockout.', 403);
            }
            $whereRole = ($targetRole !== 'all' && in_array($targetRole, VALID_ROLES, true)) ? "AND LOWER(TRIM(COALESCE(role, ''))) = ?" : "";
            $params = ($whereRole !== '') ? [$targetRole] : [];

            $stmt = $pdo->prepare("SELECT id, full_name, username, email, role FROM users WHERE LOWER(TRIM(COALESCE(status, ''))) = 'active' AND LOWER(TRIM(COALESCE(role, ''))) != 'admin' AND email IS NOT NULL AND email != '' {$whereRole} ORDER BY id ASC");
            $stmt->execute($params);
            $activeUsers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($activeUsers)) {
                jsonSuccess([
                    'totalEligible' => 0,
                    'sentCount'     => 0,
                    'failedCount'   => 0,
                    'message'       => 'No eligible non-admin active accounts with valid email addresses were found to send.'
                ]);
            }

            $senderName = $actor['fullName'] ?? ($actor['full_name'] ?? ($actor['username'] ?? 'Work Immersion Coordinator'));
            $sentCount = 0;
            $failedCount = 0;
            $details = [];

            foreach ($activeUsers as $u) {
                $uEmail = trim($u['email'] ?? '');
                if (!filter_var($uEmail, FILTER_VALIDATE_EMAIL)) {
                    $failedCount++;
                    $details[] = ['username' => $u['username'], 'email' => $uEmail, 'status' => 'invalid_email'];
                    continue;
                }

                $newPassword = generateComplexPassword();

                $uSender = $senderName;
                if ($u['role'] === 'student') {
                    $spStmt = $pdo->prepare("SELECT teacher_name FROM student_profiles WHERE user_id = ? OR email = ? LIMIT 1");
                    $spStmt->execute([(int)$u['id'], $uEmail]);
                    $tName = $spStmt->fetchColumn();
                    if ($tName) $uSender = $tName;
                }

                $isSent = false;
                try {
                    $isSent = sendStudentCredentialsEmail($uEmail, $u['full_name'], $u['username'], $newPassword, $uSender);
                } catch (Throwable $e) {
                    $isSent = false;
                }

                if ($isSent) {
                    persistUserPasswordHash($pdo, (int)$u['id'], password_hash($newPassword, PASSWORD_DEFAULT));
                    $sentCount++;
                    $details[] = ['username' => $u['username'], 'email' => $uEmail, 'status' => 'sent'];
                    createNotification($pdo, $u['username'], $u['role'], 'account_credentials_sent', 'Account Credentials Sent', "Your login password has been updated and emailed to {$uEmail}.", (int)$u['id']);
                } else {
                    $failedCount++;
                    $details[] = ['username' => $u['username'], 'email' => $uEmail, 'status' => 'failed'];
                }
            }

            logAudit(
                $pdo,
                $actor['username'],
                $actor['userId'],
                'Bulk Send User Account Credentials',
                'user',
                null,
                $sentCount > 0 ? 'success' : 'failed',
                "Processed " . count($activeUsers) . " accounts: {$sentCount} sent, {$failedCount} failed"
            );

            jsonSuccess([
                'totalEligible' => count($activeUsers),
                'sentCount'     => $sentCount,
                'failedCount'   => $failedCount,
                'details'       => $details,
                'message'       => "Bulk dispatch complete. Successfully emailed {$sentCount} account(s)." . ($failedCount > 0 ? " ({$failedCount} failed)." : "")
            ]);
        }

        if (isset($input['action']) && $input['action'] === 'bulk_status') {
            $userIds = $input['userIds'] ?? ($input['user_ids'] ?? ($input['ids'] ?? []));
            $newStatus = strtolower(trim($input['status'] ?? 'active'));
            if (!in_array($newStatus, VALID_STATUSES, true)) {
                jsonError('Invalid status. Allowed: active, inactive, suspended.', 422);
            }
            if (!is_array($userIds) || empty($userIds)) {
                jsonError('No user accounts selected for bulk status update.', 422);
            }
            $cleanIds = array_map('intval', array_filter($userIds, 'is_numeric'));
            if (empty($cleanIds)) {
                jsonError('No valid user IDs provided.', 422);
            }
            $inPlaceholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $upd = $pdo->prepare("UPDATE users SET status = ? WHERE id IN ({$inPlaceholders})");
            $upd->execute(array_merge([$newStatus], $cleanIds));

            $stuUpd = $pdo->prepare("UPDATE student_profiles SET status = ? WHERE user_id IN ({$inPlaceholders})");
            $stuUpd->execute(array_merge([$newStatus === 'active' ? 'active' : 'inactive'], $cleanIds));

            logAudit(
                $pdo,
                $actor['username'],
                $actor['userId'],
                "Bulk Update Status ({$newStatus})",
                'user',
                null,
                'success',
                "Updated " . count($cleanIds) . " account(s) to {$newStatus}"
            );

            jsonSuccess([
                'updatedCount' => count($cleanIds),
                'status'       => $newStatus,
                'message'      => "Successfully updated " . count($cleanIds) . " account(s) to " . ucfirst($newStatus) . "."
            ]);
        }

        if (isset($input['action']) && in_array($input['action'], ['bulk_delete_users', 'bulk_delete_selected', 'bulk_delete', 'bulk_delete_students'], true)) {
            $adminActor = requireAuth(['admin', 'teacher', 'adviser', 'coordinator', 'monitor']);
            $adminActor['userId'] = $adminActor['id'] ?? ($adminActor['userId'] ?? null);
            $actorRole = strtolower(trim((string)($adminActor['role'] ?? '')));

            $rawUserIds = $input['userIds'] ?? ($input['user_ids'] ?? ($input['ids'] ?? []));
            $rawUsernames = $input['usernames'] ?? [];
            $cleanIds = is_array($rawUserIds)
                ? array_values(array_unique(array_filter(array_map('intval', array_filter($rawUserIds, 'is_numeric')), fn($v) => $v > 0)))
                : [];
            $cleanUsernames = is_array($rawUsernames)
                ? array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), $rawUsernames), fn($v) => $v !== '')))
                : [];

            if (empty($cleanIds) && empty($cleanUsernames)) {
                jsonError('No user accounts selected for bulk deletion.', 422);
            }

            $matchedRows = [];
            $seenIds = [];
            if (!empty($cleanIds)) {
                $inPh = implode(',', array_fill(0, count($cleanIds), '?'));
                $sel = $pdo->prepare("SELECT id, username, full_name, email, role, sub_role, track, section_assignment FROM users WHERE id IN ({$inPh})");
                $sel->execute($cleanIds);
                foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $matchedRows[] = $r;
                    $seenIds[(int)$r['id']] = true;
                }
            }
            if (!empty($cleanUsernames)) {
                $uPh = implode(',', array_fill(0, count($cleanUsernames), '?'));
                $sel = $pdo->prepare("SELECT id, username, full_name, email, role, sub_role, track, section_assignment FROM users WHERE username IN ({$uPh})");
                $sel->execute($cleanUsernames);
                foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (!isset($seenIds[(int)$r['id']])) {
                        $matchedRows[] = $r;
                        $seenIds[(int)$r['id']] = true;
                    }
                }
            }

            $isStudentOnly = ($actorRole !== 'admin') || ($input['action'] === 'bulk_delete_students');

            if ($isStudentOnly) {
                $targetRows = array_values(array_filter($matchedRows, fn($r) => strtolower(trim((string)($r['role'] ?? ''))) === 'student'));
                $skippedCount = count($matchedRows) - count($targetRows);

                if (empty($targetRows)) {
                    jsonError('Bulk deletion only applies to student accounts. No valid student accounts were found.', 422);
                }
            } else {
                $actorId = (int)($adminActor['userId'] ?? 0);
                $actorUsername = strtolower(trim((string)($adminActor['username'] ?? '')));
                $targetRows = array_values(array_filter($matchedRows, function ($r) use ($actorId, $actorUsername) {
                    if ($actorId > 0 && (int)$r['id'] === $actorId) return false;
                    if ($actorUsername !== '' && strtolower(trim((string)$r['username'])) === $actorUsername) return false;
                    return true;
                }));
                $skippedCount = count($matchedRows) - count($targetRows);

                if (empty($targetRows)) {
                    jsonError('No eligible user accounts found to delete (you cannot delete your own active account).', 422);
                }
            }

            // Block deleting any teacher/adviser who still has assigned students
            $blockedTeachers = [];
            foreach ($targetRows as $chkRow) {
                $chkRole = strtolower(trim((string)($chkRow['role'] ?? '')));
                $chkSubRole = strtolower(trim((string)($chkRow['sub_role'] ?? '')));
                if (in_array($chkRole, ['teacher', 'adviser', 'teacher_adviser', 'teacher adviser'], true) && $chkSubRole !== 'monitor') {
                    $stuCnt = countTeacherAssignedStudents($pdo, $chkRow);
                    if ($stuCnt > 0) {
                        $label = trim((string)($chkRow['full_name'] ?? $chkRow['username'] ?? 'Teacher'));
                        $blockedTeachers[] = "{$label} ({$stuCnt} student" . ($stuCnt === 1 ? '' : 's') . ")";
                    }
                }
            }
            if (!empty($blockedTeachers)) {
                jsonError(
                    'Cannot delete teacher account(s) with assigned students: ' . implode(', ', $blockedTeachers) . '. Please reassign their students to another adviser from the Teacher\'s Student Roster first.',
                    409,
                    ['code' => 'TEACHER_HAS_STUDENTS']
                );
            }

            $deletedUserIds = [];
            $deletedUsernames = [];
            $deletedNames = [];

            $pdo->beginTransaction();
            try {
                foreach ($targetRows as $row) {
                    $uId = (int)$row['id'];
                    $uRole = strtolower(trim((string)($row['role'] ?? '')));
                    $uUsername = $row['username'] ?? '';
                    $uFullName = $row['full_name'] ?? '';
                    $uEmail = $row['email'] ?? '';

                    if ($uRole === 'student') {
                        deleteStudentAccountCascade($pdo, [
                            'userId'   => $uId,
                            'username' => $uUsername,
                            'email'    => $uEmail,
                            'fullName' => $uFullName,
                        ]);
                    } else {
                        if (in_array($uRole, ['teacher', 'supervisor', 'adviser', 'monitor'], true)) {
                            $pdo->prepare('UPDATE evaluations SET evaluator_id = 1 WHERE evaluator_id = ?')->execute([$uId]);
                            $pdo->prepare('UPDATE dtr_records SET teacher_id = NULL, teacher_username = NULL WHERE teacher_id = ?')->execute([$uId]);
                            $pdo->prepare('UPDATE files SET teacher_id = NULL, teacher_username = NULL WHERE teacher_id = ?')->execute([$uId]);
                            clearDeletedTeacherFromAcademicRecords($pdo, $row);
                            deleteNonStudentAccountCascade($pdo, $row);
                        }
                        if ($uUsername !== '') {
                            try {
                                $pdo->prepare('DELETE FROM notifications WHERE username = ?')->execute([$uUsername]);
                            } catch (Throwable $e) {}
                        }
                        $del = $pdo->prepare('DELETE FROM users WHERE id = ?');
                        $del->execute([$uId]);
                    }

                    $deletedUserIds[] = $uId;
                    if (!empty($uUsername)) $deletedUsernames[] = $uUsername;
                    if (!empty($uFullName)) $deletedNames[] = $uFullName;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            $deletedCount = count($deletedUserIds);
            try {
                $auditAction = $isStudentOnly ? 'Bulk Delete Student Accounts' : 'Bulk Delete User Accounts';
                $auditDesc = $isStudentOnly
                    ? "Deleted {$deletedCount} student account(s): " . implode(', ', array_slice($deletedNames ?: $deletedUsernames, 0, 10))
                    : "Deleted {$deletedCount} user account(s): " . implode(', ', array_slice($deletedNames ?: $deletedUsernames, 0, 10));

                logAudit(
                    $pdo,
                    $adminActor['username'],
                    $adminActor['userId'],
                    $auditAction,
                    'user',
                    null,
                    'success',
                    $auditDesc
                );
            } catch (Throwable $e) {}

            jsonSuccess([
                'deletedCount'     => $deletedCount,
                'skippedCount'     => $skippedCount,
                'deletedUserIds'   => $deletedUserIds,
                'deletedUsernames' => $deletedUsernames,
                'deletedNames'     => $deletedNames,
                'message'          => $isStudentOnly
                    ? "Successfully deleted {$deletedCount} student account(s)."
                    : "Successfully deleted {$deletedCount} user account(s)."
            ]);
        }

        if (isset($input['action']) && $input['action'] === 'bulk_create_students') {
            $studentsPayload = (isset($input['students']) && is_array($input['students'])) ? $input['students'] : [];
            $studentIds = $input['student_ids'] ?? ($input['studentIds'] ?? []);
            $passwordMode = strtolower(trim((string)($input['passwordMode'] ?? 'auto')));
            $defaultPassword = trim((string)($input['defaultPassword'] ?? ''));

            if ($passwordMode === 'custom') {
                $pwErr = validateComplexPassword($defaultPassword);
                if ($pwErr !== null) {
                    jsonError('Custom default password: ' . $pwErr, 422);
                }
            }

            $reqTeacherId = isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : 0);
            $reqTeacherUser = trim((string)($input['teacherUsername'] ?? ($input['teacher_username'] ?? ($actor['username'] ?? ''))));
            $reqTeacherName = trim((string)($input['teacherName'] ?? ($input['teacher_name'] ?? '')));

            if ($reqTeacherId > 0 || $reqTeacherUser !== '') {
                $tRow = lookupUserByUsernameOrId($pdo, $reqTeacherUser, $reqTeacherId);
                if ($tRow) {
                    $reqTeacherId = (int)$tRow['id'];
                    if ($reqTeacherUser === '') $reqTeacherUser = $tRow['username'];
                    if ($reqTeacherName === '' && !empty($tRow['full_name'])) $reqTeacherName = $tRow['full_name'];
                }
            }
            if ($reqTeacherId > 0 && $reqTeacherName === '') {
                $tnStmt = $pdo->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
                $tnStmt->execute([$reqTeacherId]);
                $reqTeacherName = (string)($tnStmt->fetchColumn() ?: 'Work Immersion Coordinator');
            }

            $candidates = [];
            if (!empty($studentsPayload)) {
                foreach ($studentsPayload as $item) {
                    if (!is_array($item)) continue;
                    $pId = (int)($item['profileId'] ?? ($item['id'] ?? 0));
                    $fName = trim((string)($item['fullName'] ?? ($item['full_name'] ?? ($item['name'] ?? ''))));
                    $lrnVal = trim((string)($item['lrn'] ?? ''));
                    if ($pId <= 0 && $fName === '' && $lrnVal === '') continue;

                    $sp = null;
                    if ($pId > 0) {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE id = ? LIMIT 1');
                        $q->execute([$pId]);
                        $sp = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$sp && $lrnVal !== '') {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE lrn = ? LIMIT 1');
                        $q->execute([$lrnVal]);
                        $sp = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$sp && $fName !== '') {
                        if ($reqTeacherId > 0) {
                            $q = $pdo->prepare('SELECT * FROM student_profiles WHERE full_name = ? AND (teacher_id = ? OR teacher_id IS NULL) LIMIT 1');
                            $q->execute([$fName, $reqTeacherId]);
                        } else {
                            $q = $pdo->prepare('SELECT * FROM student_profiles WHERE full_name = ? LIMIT 1');
                            $q->execute([$fName]);
                        }
                        $sp = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }

                    $candidates[] = [
                        'profile'           => $sp,
                        'fullName'          => formatFormalTitleCase($fName !== '' ? $fName : (string)($sp['full_name'] ?? '')),
                        'lrn'               => $lrnVal !== '' ? $lrnVal : trim((string)($sp['lrn'] ?? '')),
                        'username'          => trim((string)($item['username'] ?? '')),
                        'email'             => strtolower(trim((string)($item['email'] ?? ($sp['email'] ?? '')))),
                        'track'             => trim((string)($item['track'] ?? ($sp['track'] ?? 'TVL-ICT'))),
                        'section'           => formatFormalTitleCase((string)($item['section'] ?? ($sp['section'] ?? 'A'))),
                        'companyAssignment' => formatFormalTitleCase((string)($item['companyAssignment'] ?? ($item['company'] ?? ($sp['company_assignment'] ?? '')))),
                        'contactNumber'     => trim((string)($item['contactNumber'] ?? ($sp['contact_number'] ?? ''))),
                    ];
                }
            } else {
                if (!is_array($studentIds) || empty($studentIds)) {
                    $fetchNoAcc = $pdo->query('SELECT id FROM student_profiles WHERE user_id IS NULL OR user_id = 0 LIMIT 100');
                    $studentIds = $fetchNoAcc->fetchAll(PDO::FETCH_COLUMN);
                }
                if (!empty($studentIds)) {
                    $cleanSpIds = array_values(array_filter(array_map('intval', $studentIds), fn($v) => $v > 0));
                    if (!empty($cleanSpIds)) {
                        $inPlaceholders = implode(',', array_fill(0, count($cleanSpIds), '?'));
                        $stQuery = $pdo->prepare("SELECT * FROM student_profiles WHERE id IN ({$inPlaceholders})");
                        $stQuery->execute($cleanSpIds);
                        foreach ($stQuery->fetchAll(PDO::FETCH_ASSOC) as $sp) {
                            $candidates[] = [
                                'profile'           => $sp,
                                'fullName'          => formatFormalTitleCase((string)($sp['full_name'] ?? '')),
                                'lrn'               => trim((string)($sp['lrn'] ?? '')),
                                'username'          => '',
                                'email'             => strtolower(trim((string)($sp['email'] ?? ''))),
                                'track'             => trim((string)($sp['track'] ?? 'TVL-ICT')),
                                'section'           => formatFormalTitleCase((string)($sp['section'] ?? 'A')),
                                'companyAssignment' => formatFormalTitleCase((string)($sp['company_assignment'] ?? '')),
                                'contactNumber'     => trim((string)($sp['contact_number'] ?? '')),
                            ];
                        }
                    }
                }
            }

            if (empty($candidates)) {
                jsonSuccess(['createdCount' => 0, 'skippedCount' => 0, 'createdAccounts' => [], 'message' => 'No unlinked students found for account creation.']);
            }

            $createdAccounts = [];
            $skippedItems = [];
            $bulkEmailJobs = [];
            $portalUrl = buildPortalUrl();

            foreach ($candidates as $cand) {
                $st = $cand['profile'];
                $fullName = $cand['fullName'];
                if ($fullName === '') continue;

                // Skip if student profile already points to an active users row
                if ($st && !empty($st['user_id']) && (int)$st['user_id'] > 0) {
                    $chkLinked = $pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
                    $chkLinked->execute([(int)$st['user_id']]);
                    if ($chkLinked->fetchColumn()) {
                        $skippedItems[] = ['fullName' => $fullName, 'reason' => 'Account already exists'];
                        continue;
                    }
                }

                $stuEmail = $cand['email'];
                if ($stuEmail !== '' && !filter_var($stuEmail, FILTER_VALIDATE_EMAIL)) {
                    $skippedItems[] = ['fullName' => $fullName, 'reason' => 'Invalid email format'];
                    continue;
                }

                // Avoid duplicate user creation if an unlinked student user already matches email or exact full_name
                $existingUser = null;
                if ($stuEmail !== '' && !str_ends_with($stuEmail, '@tshs.edu.ph')) {
                    $uDup = $pdo->prepare("SELECT id, username, email FROM users WHERE email = ? LIMIT 1");
                    $uDup->execute([$stuEmail]);
                    $existingUser = $uDup->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if (!$existingUser) {
                    $uDupName = $pdo->prepare("SELECT id, username, email FROM users WHERE LOWER(TRIM(role)) = 'student' AND LOWER(TRIM(full_name)) = LOWER(?) LIMIT 1");
                    $uDupName->execute([$fullName]);
                    $existingUser = $uDupName->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                if ($existingUser) {
                    if ($st) {
                        $pdo->prepare('UPDATE student_profiles SET user_id = ?, email = COALESCE(NULLIF(?, ""), email) WHERE id = ?')
                            ->execute([(int)$existingUser['id'], $stuEmail !== '' ? $stuEmail : ($existingUser['email'] ?? ''), (int)$st['id']]);
                    }
                    $skippedItems[] = ['fullName' => $fullName, 'reason' => 'Linked to existing account (@' . $existingUser['username'] . ')'];
                    continue;
                }

                $baseUser = strtolower($cand['username']);
                if ($baseUser === '') {
                    if ($stuEmail !== '') {
                        $baseUser = strtolower(explode('@', $stuEmail)[0]);
                    } else {
                        $nameParts = preg_split('/\s+/', strtolower($fullName));
                        $baseUser = implode('.', array_slice($nameParts, 0, 2));
                    }
                }
                $baseUser = trim((string)preg_replace('/[^a-z0-9._-]/', '', $baseUser), '.');
                if (strlen($baseUser) < 3) {
                    $baseUser = 'student_' . ($st['id'] ?? random_int(100, 9999));
                }

                $candUser = $baseUser;
                $candIdx = 1;
                while (true) {
                    $uCheck = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
                    $uCheck->execute([$candUser]);
                    if (!$uCheck->fetch()) break;
                    $candUser = $baseUser . $candIdx;
                    $candIdx++;
                }

                $genPassword = ($passwordMode === 'custom') ? $defaultPassword : generateComplexPassword();
                $finalEmail = $stuEmail !== '' ? $stuEmail : "{$candUser}@tshs.edu.ph";

                $pdo->beginTransaction();
                try {
                    ensureStudentProfileNameColumns($pdo);
                    $nameParts = resolvePersonNameParts($cand, is_array($st) ? $st : []);
                    $genHash = password_hash($genPassword, PASSWORD_DEFAULT);
                    $pwColListSql = implode(', ', $pwCols);
                    $pwPlaceholdersSql = implode(', ', array_fill(0, count($pwCols), '?'));
                    $pwHashParams = array_fill(0, count($pwCols), $genHash);
                    $uIns = $pdo->prepare("
                        INSERT INTO users (full_name, first_name, middle_name, last_name, suffix, username, email, contact_number, role, company_assignment, track, {$pwColListSql}, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'student', ?, ?, {$pwPlaceholdersSql}, 'active')
                    ");
                    $uIns->execute(array_merge([
                        $fullName,
                        $nameParts['firstName'] !== '' ? $nameParts['firstName'] : null,
                        $nameParts['middleName'] !== '' ? $nameParts['middleName'] : null,
                        $nameParts['lastName'] !== '' ? $nameParts['lastName'] : null,
                        $nameParts['suffix'] !== '' ? $nameParts['suffix'] : null,
                        $candUser,
                        $finalEmail,
                        $cand['contactNumber'] !== '' ? $cand['contactNumber'] : null,
                        $cand['companyAssignment'] !== '' ? $cand['companyAssignment'] : null,
                        $cand['track'] !== '' ? $cand['track'] : null,
                    ], $pwHashParams));
                    $newUserId = (int)$pdo->lastInsertId();

                    $finalLrn = $cand['lrn'];
                    if ($finalLrn === '' || !preg_match('/^\d{6,}$/', $finalLrn)) {
                        $finalLrn = '123' . str_pad((string)$newUserId, 9, '0', STR_PAD_LEFT);
                    }

                    if ($st) {
                        $profileId = (int)$st['id'];
                        $pdo->prepare('UPDATE student_profiles SET user_id = ?, email = ?, first_name = COALESCE(NULLIF(first_name, ""), ?), middle_name = COALESCE(NULLIF(middle_name, ""), ?), last_name = COALESCE(NULLIF(last_name, ""), ?), suffix = COALESCE(NULLIF(suffix, ""), ?), status = "active" WHERE id = ?')
                            ->execute([
                                $newUserId,
                                $finalEmail,
                                $nameParts['firstName'] !== '' ? $nameParts['firstName'] : null,
                                $nameParts['middleName'] !== '' ? $nameParts['middleName'] : null,
                                $nameParts['lastName'] !== '' ? $nameParts['lastName'] : null,
                                $nameParts['suffix'] !== '' ? $nameParts['suffix'] : null,
                                $profileId
                            ]);
                    } else {
                        $tId = $reqTeacherId > 0 ? $reqTeacherId : null;
                        $tUser = $reqTeacherUser !== '' ? $reqTeacherUser : null;
                        $tName = $reqTeacherName !== '' ? $reqTeacherName : 'Work Immersion Coordinator';
                        $spIns = $pdo->prepare('
                            INSERT INTO student_profiles (
                                user_id, full_name, first_name, middle_name, last_name, suffix, lrn, track, section, school_year, company_assignment, contact_number, email,
                                teacher_id, teacher_username, teacher_name, status
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "active")
                        ');
                        $spIns->execute([
                            $newUserId,
                            $fullName,
                            $nameParts['firstName'] !== '' ? $nameParts['firstName'] : null,
                            $nameParts['middleName'] !== '' ? $nameParts['middleName'] : null,
                            $nameParts['lastName'] !== '' ? $nameParts['lastName'] : null,
                            $nameParts['suffix'] !== '' ? $nameParts['suffix'] : null,
                            $finalLrn,
                            $cand['track'] ?: 'TVL-ICT',
                            $cand['section'] ?: 'A',
                            '2026-2027',
                            $cand['companyAssignment'] !== '' ? $cand['companyAssignment'] : null,
                            $cand['contactNumber'] !== '' ? $cand['contactNumber'] : null,
                            $finalEmail,
                            $tId,
                            $tUser,
                            $tName,
                        ]);
                        $profileId = (int)$pdo->lastInsertId();
                    }

                    $tIdClaim = !empty($st['teacher_id']) ? (int)$st['teacher_id'] : $reqTeacherId;
                    if ($tIdClaim > 0) {
                        try {
                            $pdo->prepare('UPDATE student_roster_imports SET is_claimed = 1 WHERE teacher_id = ? AND (lrn = ? OR full_name = ?)')
                                ->execute([$tIdClaim, $finalLrn, $fullName]);
                        } catch (Throwable $e) {}
                    }

                    $pdo->commit();
                } catch (Throwable $txErr) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $skippedItems[] = ['fullName' => $fullName, 'reason' => $txErr->getMessage()];
                    continue;
                }

                try {
                    syncAnnouncementsForStudent($pdo, [
                        'userId'          => $newUserId,
                        'username'        => $candUser,
                        'email'           => $finalEmail,
                        'fullName'        => $fullName,
                        'section'         => $cand['section'] ?: ($st['section'] ?? ''),
                        'strand'          => $st['strand'] ?? '',
                        'track'           => $cand['track'] ?: ($st['track'] ?? ''),
                        'teacherId'       => !empty($st['teacher_id']) ? (int)$st['teacher_id'] : $reqTeacherId,
                        'teacherUsername' => !empty($st['teacher_username']) ? $st['teacher_username'] : $reqTeacherUser,
                        'teacherName'     => !empty($st['teacher_name']) ? $st['teacher_name'] : $reqTeacherName,
                    ]);
                } catch (Throwable $e) {}

                $shouldQueueEmail = ($stuEmail !== '' && !str_ends_with(strtolower($stuEmail), '@tshs.edu.ph'));
                if ($shouldQueueEmail) {
                    $bulkEmailJobs[] = [
                        'userId'        => $newUserId,
                        'toEmail'       => $finalEmail,
                        'fullName'      => $fullName,
                        'username'      => $candUser,
                        'password'      => $genPassword,
                        'senderTitle'   => !empty($st['teacher_name']) ? $st['teacher_name'] : ($reqTeacherName ?: 'Work Immersion Coordinator'),
                        'portalUrl'     => $portalUrl,
                        'actorUsername' => $actor['username'] ?? 'teacher',
                        'actorUserId'   => $actor['userId'] ?? null,
                        'auditScope'    => 'Student Account Credentials',
                    ];
                }

                $createdAccounts[] = [
                    'studentId'   => $profileId,
                    'userId'      => $newUserId,
                    'fullName'    => $fullName,
                    'lrn'         => $finalLrn,
                    'username'    => $candUser,
                    'email'       => $finalEmail,
                    'password'    => $genPassword,
                    'emailQueued' => $shouldQueueEmail,
                ];
            }

            if (!empty($bulkEmailJobs)) {
                dispatchCredentialsEmailAsync($bulkEmailJobs);
            }

            try {
                logAudit($pdo, $actor['username'], $actor['userId'], 'Bulk Create Student Accounts', 'user', null, 'success', "Created " . count($createdAccounts) . " student account(s)");
            } catch (Throwable $e) {}

            $createdCount = count($createdAccounts);
            $skippedCount = count($skippedItems);
            $emailedCount = count($bulkEmailJobs);
            jsonSuccess([
                'createdCount'    => $createdCount,
                'skippedCount'    => $skippedCount,
                'emailedCount'    => $emailedCount,
                'createdAccounts' => $createdAccounts,
                'skippedItems'    => $skippedItems,
                'message'         => $createdCount > 0
                    ? "Successfully created {$createdCount} student account(s)." . ($emailedCount > 0 ? " Credentials queued for {$emailedCount} email recipient(s)." : '')
                    : 'No new student accounts were created.'
            ]);
        }

        $nameParts = resolvePersonNameParts($input);
        $fullName = $nameParts['fullName'];
        $firstName = $nameParts['firstName'];
        $middleName = $nameParts['middleName'];
        $lastName = $nameParts['lastName'];
        $suffix = $nameParts['suffix'];

        $username = trim($input['username'] ?? '');
        $email = strtolower(trim($input['email'] ?? ''));
        $role = strtolower(trim($input['role'] ?? ''));
        $password = trim($input['password'] ?? '');
        $status = strtolower(trim($input['status'] ?? 'active'));
        $contactNumber = trim($input['contactNumber'] ?? ($input['contact_number'] ?? ($input['phone'] ?? '')));

        // Initialize email notification tracking variables across all roles
        $emailSent = false;
        $targetEmail = $email !== '' ? $email : null;
        $emailError = null;

        if ($fullName === '' || $username === '' || $role === '' || $password === '') {
            jsonError('Full name, username, role, and password are required.');
        }
        if ($email === '') {
            jsonError('Email address is required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonError('Please enter a valid email address (e.g. user@deped.gov.ph or user@gmail.com).', 422);
        }
        if (preg_match('/[0-9]/', $fullName)) {
            jsonError('Full name cannot contain numbers. Letters only.', 422);
        }
        if ($role === 'admin') {
            $adminCount = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE role = "admin"')->fetchColumn();
            if ($adminCount > 0) {
                jsonError('Only one system administrator account is allowed.', 422);
            }
        }

        if (!in_array($role, VALID_ROLES, true)) {
            jsonError('Invalid role. Allowed: admin, teacher, student, supervisor.');
        }
        $pwErr = validateComplexPassword($password);
        if ($pwErr !== null) {
            jsonError($pwErr, 422);
        }
        if (!in_array($status, VALID_STATUSES, true)) {
            jsonError('Invalid status.');
        }

        // Strict duplicate-prevention validation: Full Name (case-insensitive)
        $fnCheck = $pdo->prepare('SELECT id, full_name, username, email FROM users WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) LIMIT 1');
        $fnCheck->execute([$fullName]);
        $existingNameUser = $fnCheck->fetch(PDO::FETCH_ASSOC);
        if ($existingNameUser) {
            logAudit($pdo, $actor['username'], $actor['userId'], 'Create Account - ' . $fullName, 'user', null, 'failed', 'Full name already exists');
            jsonError("The full name '{$fullName}' is already registered in the system (assigned to user @{$existingNameUser['username']}).", 409, ['field' => 'fullName']);
        }

        // Strict duplicate-prevention validation: Email Address (case-insensitive)
        $emCheck = $pdo->prepare('SELECT id, full_name, username, email FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1');
        $emCheck->execute([$email]);
        $existingEmailUser = $emCheck->fetch(PDO::FETCH_ASSOC);
        if ($existingEmailUser) {
            logAudit($pdo, $actor['username'], $actor['userId'], 'Create Account - ' . $email, 'user', null, 'failed', 'Email already exists');
            jsonError("The email address '{$email}' is already registered to user '{$existingEmailUser['full_name']}' (@{$existingEmailUser['username']}).", 409, ['field' => 'email']);
        }

        // Strict duplicate-prevention validation: Login Username (case-insensitive)
        $check = $pdo->prepare('SELECT id, full_name, username FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
        $check->execute([$username]);
        $existingUserRow = $check->fetch(PDO::FETCH_ASSOC);
        if ($existingUserRow) {
            logAudit($pdo, $actor['username'], $actor['userId'], 'Create Account - ' . $username, 'user', null, 'failed', 'Username already exists');
            jsonError("The login username '{$username}' is already taken by '{$existingUserRow['full_name']}'.", 409, ['field' => 'username']);
        }

        $isTeacherOrMonitorRole = in_array($role, ['teacher', 'adviser', 'monitor'], true) || !empty($input['subRole']) || !empty($input['sub_role']);
        if ($isTeacherOrMonitorRole) {
            $rawCompanyInput = $input['companyAssignments'] ?? ($input['company_assignments'] ?? ($input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? ''))));
            $companyAssignment = serializeCompanyAssignments($rawCompanyInput) ?? '';
        } else {
            $companyAssignment = formatFormalTitleCase($input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? '')));
        }

        if ($role === 'monitor' && $companyAssignment === '') {
            jsonError('At least one Partner Host Company Assignment is required for Teacher Monitor accounts.', 400, ['field' => 'companyAssignment']);
        }
        if ($isTeacherOrMonitorRole && $companyAssignment !== '' && !in_array(strtolower(trim((string)$status)), ['inactive', 'deleted', 'suspended'], true)) {
            $assignedList = parseCompanyAssignmentList($companyAssignment);
            $conflict = findConflictingCompanyMonitor($pdo, $assignedList, 0);
            if ($conflict) {
                $owner = $conflict['owner'];
                $compLabel = $conflict['company'];
                jsonError("Partner company '{$compLabel}' already has an assigned monitor ({$owner['full_name']} - @{$owner['username']}). Only 1 monitor is allowed per company.", 409, ['field' => 'companyAssignment']);
            }
        }
        if ($role === 'supervisor') {
            if ($companyAssignment === '') {
                jsonError('Company Assignment is required for Supervisor accounts.');
            }
            $supCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role = "supervisor" AND company_assignment = ? AND status = "active"');
            $supCheck->execute([$companyAssignment]);
            $existingSup = $supCheck->fetch();
            if ($existingSup) {
                jsonError("A supervisor ({$existingSup['full_name']} - @{$existingSup['username']}) is already assigned to {$companyAssignment}.");
            }
        }

        $sectionAssignment = formatFormalTitleCase($input['sectionAssignment'] ?? ($input['section_assignment'] ?? ($input['advisorySection'] ?? ($input['section'] ?? ''))));
        $track = trim($input['track'] ?? ($input['strand'] ?? ''));
        if (in_array($role, ['teacher', 'adviser']) && $sectionAssignment !== '') {
            if ($track !== '') {
                $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND LOWER(REPLACE(TRIM(COALESCE(track, "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) AND status = "active"');
                $secCheck->execute([$sectionAssignment, $track]);
            } else {
                $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND TRIM(COALESCE(track, "")) = "" AND status = "active"');
                $secCheck->execute([$sectionAssignment]);
            }
            $existingTeacher = $secCheck->fetch();
            if ($existingTeacher) {
                $trackLabel = $track !== '' ? " under '{$track}'" : '';
                jsonError("Section '{$sectionAssignment}'{$trackLabel} is already occupied by teacher {$existingTeacher['full_name']} (@{$existingTeacher['username']}). Only one teacher is allowed per strand section.");
            }
        }
        $subRole = ($role === 'monitor' || !empty($input['subRole']) || !empty($input['sub_role'])) ? 'monitor' : null;
        $newPwHash = password_hash($password, PASSWORD_DEFAULT);
        $pwColListSql = implode(', ', $pwCols);
        $pwPlaceholdersSql = implode(', ', array_fill(0, count($pwCols), '?'));
        $pwHashParams = array_fill(0, count($pwCols), $newPwHash);
        $stmt = $pdo->prepare(
            "INSERT INTO users (full_name, first_name, middle_name, last_name, suffix, username, email, contact_number, role, sub_role, company_assignment, section_assignment, track, {$pwColListSql}, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$pwPlaceholdersSql}, ?)"
        );
        $stmt->execute(array_merge([
            $fullName,
            $firstName !== '' ? $firstName : null,
            $middleName !== '' ? $middleName : null,
            $lastName !== '' ? $lastName : null,
            $suffix !== '' ? $suffix : null,
            $username,
            $email !== '' ? $email : null,
            $contactNumber !== '' ? $contactNumber : null,
            $role,
            $subRole,
            $companyAssignment !== '' ? $companyAssignment : null,
            $sectionAssignment !== '' ? $sectionAssignment : null,
            $track !== '' ? $track : null,
        ], $pwHashParams, [
            $status,
        ]));

        $id = (int) $pdo->lastInsertId();

        if (in_array($role, ['teacher', 'adviser']) && $sectionAssignment !== '' && $track !== '') {
            try {
                $pdo->prepare('UPDATE academic_records SET teacher_name = ? WHERE LOWER(REPLACE(TRIM(strand_code), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) AND LOWER(TRIM(section_name)) = LOWER(TRIM(?))')
                    ->execute([$fullName, $track, $sectionAssignment]);
            } catch (Throwable $e) {}
        }

        if ($isTeacherOrMonitorRole && $companyAssignment !== '' && function_exists('syncCompanyMonitorStudents')) {
            syncCompanyMonitorStudents($pdo, parseCompanyAssignmentList($companyAssignment));
        }

        if ($role !== 'student') {
            purgeOrphanedDataForNewUser($pdo, $role, [
                'userId'   => $id,
                'username' => $username,
                'email'    => $email,
                'fullName' => $fullName,
            ]);
        }

        if ($role === 'student') {
            $lrn = trim($input['lrn'] ?? '');
            if ($lrn === '') {
                $lrn = '123' . str_pad((string)$id, 9, '0', STR_PAD_LEFT);
            }
            $track = trim($input['track'] ?? 'TVL-ICT');
            $section = formatFormalTitleCase($input['section'] ?? 'A');
            $schoolYear = trim($input['schoolYear'] ?? ($input['school_year'] ?? '2026-2027'));
            $companyAssignment = formatFormalTitleCase($input['companyAssignment'] ?? ($input['company_assignment'] ?? ''));
            $teacherId = isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : 0);
            $teacherUsername = trim($input['teacherUsername'] ?? ($input['teacher_username'] ?? ''));
            $teacherName = formatFormalTitleCase($input['teacherName'] ?? ($input['teacher_name'] ?? ''));
            $dob = trim($input['dob'] ?? ($input['birthdate'] ?? ''));

            // --- Resolve teacherId: validate FK against users table ---
            // If the supplied teacherId doesn't exist, resolve by username or actor
            if ($teacherId > 0) {
                $tCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE id = ? AND role = "teacher"');
                $tCheck->execute([$teacherId]);
                $tRow = $tCheck->fetch();
                if (!$tRow) {
                    $teacherId = 0; // invalid, will re-resolve below
                } else {
                    if (empty($teacherName))    $teacherName    = $tRow['full_name'];
                    if (empty($teacherUsername)) $teacherUsername = $tRow['username'];
                }
            }
            if ($teacherId <= 0) {
                // Try to resolve by teacherUsername from payload, then actorUsername
                $lookupUsername = $teacherUsername ?: ($input['actorUsername'] ?? '');
                if ($lookupUsername !== '') {
                    $tCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE username = ? AND role = "teacher"');
                    $tCheck->execute([$lookupUsername]);
                    $tRow = $tCheck->fetch();
                    if ($tRow) {
                        $teacherId       = (int)$tRow['id'];
                        $teacherName     = $teacherName     ?: $tRow['full_name'];
                        $teacherUsername = $teacherUsername ?: $tRow['username'];
                    }
                }
            }
            if ($teacherId <= 0 && $section !== '') {
                // Match active teacher assigned to this student's track + section (never across another strand)
                $tCheckSec = $pdo->prepare(
                    "SELECT id, full_name, username FROM users
                     WHERE role IN ('teacher', 'adviser')
                       AND LOWER(TRIM(COALESCE(section_assignment, ''))) = LOWER(TRIM(?))
                       AND (? = '' OR LOWER(REPLACE(TRIM(COALESCE(track, '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')))
                       AND status = 'active'
                     LIMIT 1"
                );
                $tCheckSec->execute([$section, $track, $track]);
                $tRowSec = $tCheckSec->fetch();
                if ($tRowSec) {
                    $teacherId       = (int)$tRowSec['id'];
                    $teacherName     = $teacherName     ?: $tRowSec['full_name'];
                    $teacherUsername = $teacherUsername ?: $tRowSec['username'];
                } else {
                    $tCheckAr = $pdo->prepare(
                        "SELECT u.id, u.full_name, u.username
                         FROM academic_records ar
                         INNER JOIN users u
                           ON u.role IN ('teacher', 'adviser')
                          AND u.status = 'active'
                          AND (
                              LOWER(TRIM(u.full_name)) = LOWER(TRIM(ar.teacher_name))
                              OR LOWER(TRIM(u.username)) = LOWER(TRIM(ar.teacher_name))
                          )
                         WHERE LOWER(TRIM(ar.section_name)) = LOWER(TRIM(?))
                           AND (? = '' OR LOWER(REPLACE(TRIM(ar.strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')))
                           AND TRIM(COALESCE(ar.teacher_name, '')) != ''
                         ORDER BY ar.id ASC
                         LIMIT 1"
                    );
                    $tCheckAr->execute([$section, $track, $track]);
                    $tRowAr = $tCheckAr->fetch();
                    if ($tRowAr) {
                        $teacherId       = (int)$tRowAr['id'];
                        $teacherName     = $teacherName     ?: $tRowAr['full_name'];
                        $teacherUsername = $teacherUsername ?: $tRowAr['username'];
                    }
                }
            }
            if ($teacherId <= 0) {
                // Last resort: pick the first teacher in the DB
                $tCheck = $pdo->query('SELECT id, full_name, username FROM users WHERE role = "teacher" LIMIT 1');
                $tRow = $tCheck->fetch();
                if ($tRow) {
                    $teacherId       = (int)$tRow['id'];
                    $teacherName     = $teacherName     ?: $tRow['full_name'];
                    $teacherUsername = $teacherUsername ?: $tRow['username'];
                } else {
                    $teacherId = null; // No teacher in DB at all
                }
            }
            $gender = trim($input['gender'] ?? '');
            $address = formatFormalTitleCase($input['address'] ?? '');
            $guardian = formatFormalTitleCase($input['guardian'] ?? ($input['parent'] ?? ''));
            $guardianContact = trim($input['guardianContact'] ?? ($input['guardian_contact'] ?? ''));



            ensureStudentProfileNameColumns($pdo);

            $spFind = $pdo->prepare('
                SELECT id, track, section, company_assignment, contact_number, dob, gender, address, guardian, guardian_contact 
                FROM student_profiles 
                WHERE (user_id IS NULL OR user_id = 0 OR user_id = ?) 
                  AND (lrn = ? OR (email = ? AND email != "") OR full_name = ?)
                LIMIT 1
            ');
            $spFind->execute([$id, $lrn, $email, $fullName]);
            $existingSp = $spFind->fetch(PDO::FETCH_ASSOC);

            if ($existingSp) {
                
                $stUpd = $pdo->prepare('
                    UPDATE student_profiles 
                    SET user_id = ?,
                        full_name = ?,
                        first_name = COALESCE(NULLIF(?, ""), first_name),
                        middle_name = COALESCE(NULLIF(?, ""), middle_name),
                        last_name = COALESCE(NULLIF(?, ""), last_name),
                        suffix = ?,
                        lrn = ?,
                        track = COALESCE(NULLIF(?, ""), track),
                        section = COALESCE(NULLIF(?, ""), section, "A"),
                        school_year = COALESCE(NULLIF(?, ""), school_year, "2026-2027"),
                        company_assignment = COALESCE(NULLIF(?, ""), company_assignment),
                        contact_number = COALESCE(NULLIF(?, ""), contact_number),
                        email = COALESCE(NULLIF(?, ""), email),
                        dob = COALESCE(NULLIF(?, ""), dob),
                        gender = COALESCE(NULLIF(?, ""), gender),
                        address = COALESCE(NULLIF(?, ""), address),
                        guardian = COALESCE(NULLIF(?, ""), guardian),
                        guardian_contact = COALESCE(NULLIF(?, ""), guardian_contact),
                        teacher_id = ?,
                        teacher_username = ?,
                        teacher_name = ?,
                        status = ?
                    WHERE id = ?
                ');
                $stUpd->execute([
                    $id,
                    $fullName,
                    $firstName,
                    $middleName,
                    $lastName,
                    $suffix !== '' ? $suffix : null,
                    $lrn,
                    $track !== '' ? $track : null,
                    $section !== '' ? $section : null,
                    $schoolYear !== '' ? $schoolYear : null,
                    $companyAssignment !== '' ? $companyAssignment : null,
                    $contactNumber !== '' ? $contactNumber : null,
                    $email !== '' ? $email : "{$username}@tshs.edu.ph",
                    $dob !== '' ? $dob : null,
                    $gender !== '' ? $gender : null,
                    $address !== '' ? $address : null,
                    $guardian !== '' ? $guardian : null,
                    $guardianContact !== '' ? $guardianContact : null,
                    $teacherId,
                    $teacherUsername,
                    $teacherName,
                    $status === 'active' ? 'active' : 'inactive',
                    (int)$existingSp['id']
                ]);
            } else {
                purgeOrphanedDataForNewUser($pdo, 'student', [
                    'userId'   => $id,
                    'username' => $username,
                    'email'    => $email !== '' ? $email : "{$username}@tshs.edu.ph",
                    'fullName' => $fullName,
                    'lrn'      => $lrn,
                ]);

                $stIns = $pdo->prepare('
                    INSERT INTO student_profiles (
                        user_id, full_name, first_name, middle_name, last_name, suffix, lrn, track, section, school_year, company_assignment, contact_number, email, 
                        dob, gender, address, guardian, guardian_contact, teacher_id, teacher_username, teacher_name, status
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ');
                $stIns->execute([
                    $id,
                    $fullName,
                    $firstName !== '' ? $firstName : null,
                    $middleName !== '' ? $middleName : null,
                    $lastName !== '' ? $lastName : null,
                    $suffix !== '' ? $suffix : null,
                    $lrn,
                    $track ?: 'TVL-ICT',
                    $section ?: 'A',
                    $schoolYear ?: '2026-2027',
                    $companyAssignment ?: null,
                    $contactNumber !== '' ? $contactNumber : null,
                    $email !== '' ? $email : "{$username}@tshs.edu.ph",
                    $dob !== '' ? $dob : null,
                    $gender !== '' ? $gender : null,
                    $address !== '' ? $address : null,
                    $guardian !== '' ? $guardian : null,
                    $guardianContact !== '' ? $guardianContact : null,
                    $teacherId,
                    $teacherUsername,
                    $teacherName,
                    $status === 'active' ? 'active' : 'inactive'
                ]);
            }

            if ($teacherId && $lrn !== '') {
                try {
                    $pdo->prepare('UPDATE student_roster_imports SET is_claimed = 1 WHERE teacher_id = ? AND (lrn = ? OR full_name = ?)')
                        ->execute([$teacherId, $lrn, $fullName]);
                } catch (Throwable $e) {}
            }

            try {
                syncAnnouncementsForStudent($pdo, [
                    'userId'          => $id,
                    'username'        => $username,
                    'email'           => $email !== '' ? $email : "{$username}@tshs.edu.ph",
                    'fullName'        => $fullName,
                    'section'         => $section,
                    'strand'          => $input['strand'] ?? '',
                    'track'           => $track,
                    'teacherId'       => $teacherId,
                    'teacherUsername' => $teacherUsername,
                    'teacherName'     => $teacherName,
                ]);
            } catch (Throwable $e) {}

            if ($companyAssignment !== '' && !in_array(strtolower($companyAssignment), ['not assigned', 'unassigned', 'none', 'null'], true) && function_exists('syncCompanyMonitorStudents')) {
                syncCompanyMonitorStudents($pdo, [$companyAssignment]);
            }

            $targetEmail = $email !== '' ? $email : "{$username}@tshs.edu.ph";
            $emailSent = false;
            $emailQueued = false;
            $emailError = null;
            if (!empty($targetEmail) && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $emailQueued = dispatchCredentialsEmailAsync([[
                    'userId'        => $id,
                    'toEmail'       => $targetEmail,
                    'fullName'      => $fullName,
                    'username'      => $username,
                    'password'      => $password,
                    'senderTitle'   => $teacherName ?: 'Work Immersion Coordinator',
                    'portalUrl'     => buildPortalUrl(),
                    'actorUsername' => $actor['username'] ?? 'admin',
                    'actorUserId'   => $actor['userId'] ?? null,
                    'auditScope'    => 'Student Account Credentials',
                ]]);
                $emailSent = $emailQueued;
            } else {
                $emailError = "No valid email address provided ({$targetEmail}).";
            }
        } else {
            // For Teacher, Monitor, Supervisor, and Administrator accounts:
            $emailQueued = false;
            if (!empty($targetEmail) && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $senderTitle = ($role === 'teacher') ? 'DepEd Immersion Office' : 'System Administrator';
                $emailQueued = dispatchCredentialsEmailAsync([[
                    'userId'        => $id,
                    'toEmail'       => $targetEmail,
                    'fullName'      => $fullName,
                    'username'      => $username,
                    'password'      => $password,
                    'senderTitle'   => $senderTitle,
                    'portalUrl'     => buildPortalUrl(),
                    'actorUsername' => $actor['username'] ?? 'admin',
                    'actorUserId'   => $actor['userId'] ?? null,
                    'auditScope'    => 'Account Credentials',
                ]]);
                $emailSent = $emailQueued;
            }
        }

        logAudit($pdo, $actor['username'], $actor['userId'], 'Create Account - ' . $fullName, 'user', $id);

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $createdUser = mapUserRow($stmt->fetch());
        $createdUser['emailSent'] = (bool)$emailSent;
        $createdUser['emailQueued'] = (bool)$emailQueued;
        $createdUser['targetEmail'] = $targetEmail;
        if ($emailError) {
            $createdUser['emailWarning'] = $emailError;
        }
        jsonSuccess($createdUser);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $actor = requireAuth(['admin', 'teacher', 'monitor', 'supervisor', 'student']);
        $actor['userId'] = $actor['id'] ?? ($actor['userId'] ?? null);
        $input = getJsonInput();
        $idParam = $_GET['id'] ?? ($_GET['username'] ?? ($input['id'] ?? ($input['username'] ?? '')));
        if ($idParam === '') {
            jsonError('Invalid account ID or username.');
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? OR username = ?');
        $stmt->execute([is_numeric($idParam) ? (int) $idParam : 0, (string) $idParam]);
        $existing = $stmt->fetch();
        if (!$existing) {
            try {
                $pdo->prepare('DELETE FROM student_profiles WHERE full_name = ? OR email = ?')->execute([(string)$idParam, (string)$idParam]);
                $pdo->prepare('DELETE FROM dtr_records WHERE student_name = ? OR username = ?')->execute([(string)$idParam, (string)$idParam]);
                $pdo->prepare('DELETE FROM accomplishment_journals WHERE student_name = ? OR username = ?')->execute([(string)$idParam, (string)$idParam]);
            } catch (Throwable $e) {}
            jsonSuccess(['deleted' => true, 'alreadyDeleted' => true]);
        }
        $id = (int) $existing['id'];

        // Resolve actor credentials and roles
        $reqActorUser = trim((string)($_SERVER['HTTP_X_ACTOR_USERNAME'] ?? ($input['actorUsername'] ?? ($input['actor_username'] ?? ($_GET['actorUsername'] ?? ($_GET['actor_username'] ?? ''))))));
        $reqActorRole = strtolower(trim((string)($_SERVER['HTTP_X_ACTOR_ROLE'] ?? ($input['actorRole'] ?? ($input['actor_role'] ?? ($_GET['actorRole'] ?? ($_GET['actor_role'] ?? '')))))));
        if ($reqActorUser !== '' && strtolower($reqActorUser) !== 'guest') {
            try {
                $stmtAct = $pdo->prepare("SELECT id, username, role, status FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) AND LOWER(TRIM(COALESCE(status, ''))) = 'active' LIMIT 1");
                $stmtAct->execute([$reqActorUser]);
                $actRow = $stmtAct->fetch(PDO::FETCH_ASSOC);
                if ($actRow) {
                    $actor = [
                        'id' => (int)$actRow['id'],
                        'userId' => (int)$actRow['id'],
                        'username' => $actRow['username'],
                        'role' => strtolower($actRow['role'])
                    ];
                }
            } catch (Throwable $e) {}
        }
        if ($reqActorRole === 'admin' && empty($actor['role'])) {
            $actor['role'] = 'admin';
        }

        // Non-admin and non-teacher users can only update their own profile
        $actorRole = strtolower($actor['role'] ?? ($reqActorRole ?: ''));
        $actorUsername = $actor['username'] ?? $reqActorUser;
        $actorId = (int)($actor['id'] ?? 0);
        if ($actorRole !== 'admin' && $actorRole !== 'teacher') {
            $sameUser = strtolower(trim((string)($existing['username'] ?? ''))) === strtolower(trim((string)$actorUsername));
            if (!$sameUser && $id !== $actorId) {
                jsonError('Unauthorized: You can only edit your own account.', 403);
            }
        }

        $rawStatusInput = strtolower(trim((string)($input['status'] ?? '')));
        if ($rawStatusInput === 'disabled') {
            $rawStatusInput = 'inactive';
        }
        $nonMetaKeys = array_diff(
            array_keys($input),
            ['status', 'id', 'username', 'actorUsername', 'actor_username', 'actorRole', 'actor_role', 'actorId', 'actor_id']
        );
        if (
            array_key_exists('status', $input)
            && in_array($rawStatusInput, ['active', 'inactive', 'suspended'], true)
            && count($nonMetaKeys) === 0
            && ($actorRole === 'admin' || ($actorRole === 'teacher' && strtolower((string)($existing['role'] ?? '')) === 'student'))
        ) {
            $existingRoleLower = strtolower(trim((string)($existing['role'] ?? '')));
            $existingSubRoleLower = strtolower(trim((string)($existing['sub_role'] ?? '')));
            $existingCompany = (string)($existing['company_assignment'] ?? '');
            $existingSection = trim((string)($existing['section_assignment'] ?? ''));

            if ($rawStatusInput === 'active') {
                if ((in_array($existingRoleLower, ['teacher', 'adviser', 'monitor'], true) || $existingSubRoleLower === 'monitor') && trim($existingCompany) !== '') {
                    $assignedList = parseCompanyAssignmentList($existingCompany);
                    $conflict = findConflictingCompanyMonitor($pdo, $assignedList, $id);
                    if ($conflict) {
                        $owner = $conflict['owner'];
                        $compLabel = $conflict['company'];
                        jsonError("Partner company '{$compLabel}' already has an assigned monitor ({$owner['full_name']} - @{$owner['username']}). Only 1 monitor is allowed per company.", 409, ['field' => 'companyAssignment']);
                    }
                }
                if ($existingRoleLower === 'supervisor' && trim($existingCompany) !== '') {
                    $supCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role = "supervisor" AND LOWER(TRIM(company_assignment)) = LOWER(TRIM(?)) AND status = "active" AND id != ?');
                    $supCheck->execute([trim($existingCompany), $id]);
                    $existingSup = $supCheck->fetch();
                    if ($existingSup) {
                        jsonError("A supervisor ({$existingSup['full_name']} - @{$existingSup['username']}) is already assigned to {$existingCompany}.", 409);
                    }
                }
                if (in_array($existingRoleLower, ['teacher', 'adviser'], true) && $existingSection !== '') {
                    $existingTrack = trim((string)($existing['track'] ?? ''));
                    if ($existingTrack !== '') {
                        $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND LOWER(REPLACE(TRIM(COALESCE(track, "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) AND status = "active" AND id != ?');
                        $secCheck->execute([$existingSection, $existingTrack, $id]);
                    } else {
                        $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND TRIM(COALESCE(track, "")) = "" AND status = "active" AND id != ?');
                        $secCheck->execute([$existingSection, $id]);
                    }
                    $existingTeacher = $secCheck->fetch();
                    if ($existingTeacher) {
                        $trackLabel = $existingTrack !== '' ? " under '{$existingTrack}'" : '';
                        jsonError("Section '{$existingSection}'{$trackLabel} is already occupied by teacher {$existingTeacher['full_name']} (@{$existingTeacher['username']}). Only one teacher is allowed per strand section.", 409);
                    }
                }
            }

            $updStatus = $pdo->prepare('UPDATE users SET status = ? WHERE id = ?');
            $updStatus->execute([$rawStatusInput, $id]);

            if ($existingRoleLower === 'student') {
                $pdo->prepare('UPDATE student_profiles SET status = ? WHERE user_id = ?')->execute([$rawStatusInput === 'active' ? 'active' : 'inactive', $id]);
            }

            $auditLabel = ($rawStatusInput === 'active' ? 'Activate Account - ' : 'Deactivate Account - ') . ($existing['full_name'] ?: $existing['username']);
            logAudit(
                $pdo,
                $actor['username'],
                $actor['userId'],
                $auditLabel,
                'user',
                $id,
                'success',
                "Status changed to {$rawStatusInput}"
            );

            $freshStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $freshStmt->execute([$id]);
            jsonSuccess(mapUserRow($freshStmt->fetch()));
        }

        // Fast-path for password-only resets/changes (bypasses unrelated full-profile validations)
        $nonPasswordMetaKeys = array_diff(
            array_keys($input),
            ['password', 'currentPassword', 'id', 'username', 'actorUsername', 'actor_username', 'actorRole', 'actor_role', 'actorId', 'actor_id', 'sendCredentials', 'send_credentials']
        );
        if (array_key_exists('password', $input) && count($nonPasswordMetaKeys) === 0) {
            $newPasswordOnly = trim((string)($input['password'] ?? ''));
            if ($newPasswordOnly === '') {
                jsonError('New password is required.', 422);
            }
            $pwErrOnly = validateComplexPassword($newPasswordOnly);
            if ($pwErrOnly !== null) {
                jsonError($pwErrOnly, 422);
            }

            $rawCurPwOnly = (string)($input['currentPassword'] ?? '');
            $curPwOnly = trim($rawCurPwOnly);
            if ($curPwOnly !== '') {
                $hasAnyStoredPwOnly = trim((string)($existing[$pwCol] ?? '')) !== ''
                    || trim((string)($existing['password_hash'] ?? '')) !== ''
                    || trim((string)($existing['pin_hash'] ?? '')) !== ''
                    || trim((string)($existing['password'] ?? '')) !== '';
                if ($hasAnyStoredPwOnly) {
                    $curCheckOnly = verifyUserPasswordAgainstRow($existing, $rawCurPwOnly, $pwCol);
                    if (empty($curCheckOnly['valid'])) {
                        jsonError('Current password is incorrect.', 400);
                    }
                }
            }

            persistUserPasswordHash($pdo, $id, password_hash($newPasswordOnly, PASSWORD_DEFAULT));

            try {
                logAudit(
                    $pdo,
                    $actor['username'],
                    $actor['userId'],
                    'Reset Password - ' . ($existing['full_name'] ?: $existing['username']),
                    'user',
                    $id,
                    'success',
                    'Password updated'
                );
            } catch (Throwable $e) {}

            $freshStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $freshStmt->execute([$id]);
            jsonSuccess(mapUserRow($freshStmt->fetch()));
        }

        $nameParts = resolvePersonNameParts($input, $existing);
        $fullName = $nameParts['fullName'];
        $firstName = $nameParts['firstName'];
        $middleName = $nameParts['middleName'];
        $lastName = $nameParts['lastName'];
        $suffix = $nameParts['suffix'];

        $username = trim($input['username'] ?? $existing['username']);
        $email = array_key_exists('email', $input) ? trim((string) $input['email']) : $existing['email'];
        $role = strtolower(trim($input['role'] ?? $existing['role']));
        $status = strtolower(trim($input['status'] ?? $existing['status']));
        if ($status === 'disabled') {
            $status = 'inactive';
        }
        $isDeactivating = in_array($status, ['inactive', 'suspended'], true);
        $password = trim($input['password'] ?? '');

        if (!$isDeactivating && array_key_exists('email', $input)) {
            $checkEmail = trim((string)$input['email']);
            if ($checkEmail === '') {
                jsonError('Email address cannot be empty.');
            }
            if (!filter_var($checkEmail, FILTER_VALIDATE_EMAIL)) {
                jsonError('Please enter a valid email address (e.g. user@deped.gov.ph or user@gmail.com).', 422);
            }
        }
        $contactNumber = array_key_exists('contactNumber', $input) ? trim((string) $input['contactNumber']) : (array_key_exists('contact_number', $input) ? trim((string) $input['contact_number']) : $existing['contact_number']);

        if (!$isDeactivating) {
            if ($fullName === '' || $username === '') {
                jsonError('Full name and username are required.');
            }
            if (preg_match('/[0-9]/', $fullName)) {
                jsonError('Full name cannot contain numbers. Letters only.', 422);
            }
        } else {
            if ($fullName === '') $fullName = (string)($existing['full_name'] ?? $existing['username'] ?? '');
            if ($username === '') $username = (string)($existing['username'] ?? '');
        }
        if ($role === 'admin' && strtolower($existing['role'] ?? '') !== 'admin') {
            $adminCount = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE role = "admin"')->fetchColumn();
            if ($adminCount > 0) {
                jsonError('Only one system administrator account is allowed.', 422);
            }
        }

        if (!in_array($role, VALID_ROLES, true)) {
            jsonError('Invalid role.');
        }
        if (!in_array($status, VALID_STATUSES, true)) {
            jsonError('Invalid status.');
        }
        if ($password !== '') {
            $pwErr = validateComplexPassword($password);
            if ($pwErr !== null) {
                jsonError($pwErr, 422);
            }
        }

        $rawCurrentPassword = (string)($input['currentPassword'] ?? '');
        $currentPassword = trim($rawCurrentPassword);
        if ($currentPassword !== '') {
            $hasAnyStoredPw = trim((string)($existing[$pwCol] ?? '')) !== ''
                || trim((string)($existing['password_hash'] ?? '')) !== ''
                || trim((string)($existing['pin_hash'] ?? '')) !== ''
                || trim((string)($existing['password'] ?? '')) !== '';
            if ($hasAnyStoredPw) {
                $curCheck = verifyUserPasswordAgainstRow($existing, $rawCurrentPassword, $pwCol);
                if (empty($curCheck['valid'])) {
                    jsonError('Current password is incorrect.', 400);
                }
            }
        }

        $isTeacherOrMonitorEdit = in_array($role, ['teacher', 'adviser', 'monitor'], true) || !empty($input['subRole']) || !empty($input['sub_role']);
        $hasCompanyListInput = array_key_exists('companyAssignments', $input) || array_key_exists('company_assignments', $input);
        $hasSingleCompanyInput = array_key_exists('companyAssignment', $input) || array_key_exists('company_assignment', $input) || array_key_exists('company', $input);
        if ($isTeacherOrMonitorEdit && ($hasCompanyListInput || $hasSingleCompanyInput)) {
            $rawCompanyEdit = $input['companyAssignments'] ?? ($input['company_assignments'] ?? ($input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? ''))));
            $companyAssignment = serializeCompanyAssignments($rawCompanyEdit);
        } elseif ($hasSingleCompanyInput) {
            $rawSingleEdit = $input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? ''));
            $companyAssignment = formatFormalTitleCase((string) $rawSingleEdit);
        } else {
            $companyAssignment = $existing['company_assignment'] ?? null;
        }

        if (!$isDeactivating && $role === 'monitor' && ($companyAssignment === null || trim((string)$companyAssignment) === '')) {
            jsonError('At least one Partner Host Company Assignment is required for Teacher Monitor accounts.', 400, ['field' => 'companyAssignment']);
        }
        if (!$isDeactivating && $isTeacherOrMonitorEdit && !empty($companyAssignment) && !in_array(strtolower(trim((string)$status)), ['inactive', 'deleted', 'suspended'], true)) {
            $assignedList = parseCompanyAssignmentList($companyAssignment);
            $conflict = findConflictingCompanyMonitor($pdo, $assignedList, $id);
            if ($conflict) {
                $owner = $conflict['owner'];
                $compLabel = $conflict['company'];
                jsonError("Partner company '{$compLabel}' already has an assigned monitor ({$owner['full_name']} - @{$owner['username']}). Only 1 monitor is allowed per company.", 409, ['field' => 'companyAssignment']);
            }
        }
        if (!$isDeactivating && $role === 'supervisor' && !empty($companyAssignment)) {
            $supCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role = "supervisor" AND company_assignment = ? AND status = "active" AND id != ?');
            $supCheck->execute([$companyAssignment, $id]);
            $existingSup = $supCheck->fetch();
            if ($existingSup) {
                jsonError("A supervisor ({$existingSup['full_name']} - @{$existingSup['username']}) is already assigned to {$companyAssignment}.");
            }
        }

        // Strict duplicate-prevention validation: Full Name (case-insensitive, excluding self)
        if ($fullName !== '') {
            $fnCheck = $pdo->prepare('SELECT id, full_name, username, email FROM users WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) AND id != ? LIMIT 1');
            $fnCheck->execute([$fullName, $id]);
            $existingNameUser = $fnCheck->fetch(PDO::FETCH_ASSOC);
            if ($existingNameUser) {
                logAudit($pdo, $actor['username'], $actor['userId'], 'Edit Account - ' . $fullName, 'user', $id, 'failed', 'Full name already exists');
                jsonError("The full name '{$fullName}' is already registered to another user account (@{$existingNameUser['username']}).", 409, ['field' => 'fullName']);
            }
        }

        // Strict duplicate-prevention validation: Email Address (case-insensitive, excluding self)
        if ($email !== '' && $email !== null) {
            $emCheck = $pdo->prepare('SELECT id, full_name, username, email FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) AND id != ? LIMIT 1');
            $emCheck->execute([$email, $id]);
            $existingEmailUser = $emCheck->fetch(PDO::FETCH_ASSOC);
            if ($existingEmailUser) {
                logAudit($pdo, $actor['username'], $actor['userId'], 'Edit Account - ' . $email, 'user', $id, 'failed', 'Email already exists');
                jsonError("The email address '{$email}' is already registered to user '{$existingEmailUser['full_name']}' (@{$existingEmailUser['username']}).", 409, ['field' => 'email']);
            }
        }

        // Strict duplicate-prevention validation: Login Username (case-insensitive, excluding self)
        if ($username !== '') {
            $check = $pdo->prepare('SELECT id, full_name, username FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) AND id != ? LIMIT 1');
            $check->execute([$username, $id]);
            $existingUserRow = $check->fetch(PDO::FETCH_ASSOC);
            if ($existingUserRow) {
                logAudit($pdo, $actor['username'], $actor['userId'], 'Edit Account - ' . $fullName, 'user', $id, 'failed', 'Username already exists');
                jsonError("The login username '{$username}' is already taken by '{$existingUserRow['full_name']}'.", 409, ['field' => 'username']);
            }
        }

        $sectionAssignment = array_key_exists('sectionAssignment', $input) 
            ? formatFormalTitleCase((string) $input['sectionAssignment']) 
            : (array_key_exists('section_assignment', $input) 
                ? formatFormalTitleCase((string) $input['section_assignment']) 
                : (array_key_exists('advisorySection', $input) 
                    ? formatFormalTitleCase((string) $input['advisorySection']) 
                    : (array_key_exists('section', $input) ? formatFormalTitleCase((string) $input['section']) : ($existing['section_assignment'] ?? null))));

        $track = trim($input['track'] ?? ($input['strand'] ?? ($existing['track'] ?? '')));

        if (!$isDeactivating && in_array($role, ['teacher', 'adviser']) && !empty($sectionAssignment)) {
            if ($track !== '') {
                $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND LOWER(REPLACE(TRIM(COALESCE(track, "")), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) AND id != ? AND status = "active"');
                $secCheck->execute([$sectionAssignment, $track, $id]);
            } else {
                $secCheck = $pdo->prepare('SELECT id, full_name, username FROM users WHERE role IN ("teacher", "adviser") AND LOWER(TRIM(section_assignment)) = LOWER(TRIM(?)) AND TRIM(COALESCE(track, "")) = "" AND id != ? AND status = "active"');
                $secCheck->execute([$sectionAssignment, $id]);
            }
            $existingTeacher = $secCheck->fetch();
            if ($existingTeacher) {
                $trackLabel = $track !== '' ? " under '{$track}'" : '';
                jsonError("Section '{$sectionAssignment}'{$trackLabel} is already occupied by teacher {$existingTeacher['full_name']} (@{$existingTeacher['username']}). Only one teacher is allowed per strand section.");
            }
        }

        $subRole = ($role === 'monitor' || !empty($input['subRole']) || !empty($input['sub_role'])) 
            ? 'monitor' 
            : ($role === 'teacher' ? ($existing['sub_role'] ?? null) : null);

        if ($password !== '') {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $hasPinHashCol = array_key_exists('pin_hash', $existing);
            $hasPwHashCol = array_key_exists('password_hash', $existing);
            $pwSetClause = "{$pwCol} = ?";
            $pwParams = [$newHash];
            if ($hasPinHashCol && $pwCol !== 'pin_hash') {
                $pwSetClause .= ", pin_hash = ?";
                $pwParams[] = $newHash;
            }
            if ($hasPwHashCol && $pwCol !== 'password_hash') {
                $pwSetClause .= ", password_hash = ?";
                $pwParams[] = $newHash;
            }
            $update = $pdo->prepare(
                "UPDATE users SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?, suffix = ?, username = ?, email = ?, contact_number = ?, role = ?, sub_role = ?, company_assignment = ?, section_assignment = ?, track = ?, status = ?, {$pwSetClause} WHERE id = ?"
            );
            $update->execute(array_merge([
                $fullName,
                $firstName !== '' ? $firstName : null,
                $middleName !== '' ? $middleName : null,
                $lastName !== '' ? $lastName : null,
                $suffix !== '' ? $suffix : null,
                $username,
                $email !== '' ? $email : null,
                $contactNumber !== '' ? $contactNumber : null,
                $role,
                $subRole,
                $companyAssignment !== '' ? $companyAssignment : null,
                $sectionAssignment !== '' ? $sectionAssignment : null,
                $track !== '' ? $track : null,
                $status,
            ], $pwParams, [$id]));
        } else {
            $update = $pdo->prepare(
                'UPDATE users SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?, suffix = ?, username = ?, email = ?, contact_number = ?, role = ?, sub_role = ?, company_assignment = ?, section_assignment = ?, track = ?, status = ? WHERE id = ?'
            );
            $update->execute([
                $fullName,
                $firstName !== '' ? $firstName : null,
                $middleName !== '' ? $middleName : null,
                $lastName !== '' ? $lastName : null,
                $suffix !== '' ? $suffix : null,
                $username,
                $email !== '' ? $email : null,
                $contactNumber !== '' ? $contactNumber : null,
                $role,
                $subRole,
                $companyAssignment !== '' ? $companyAssignment : null,
                $sectionAssignment !== '' ? $sectionAssignment : null,
                $track !== '' ? $track : null,
                $status,
                $id,
            ]);
        }

        if (in_array($existing['role'] ?? '', ['teacher', 'adviser'])) {
            $oldSec = trim((string)($existing['section_assignment'] ?? ''));
            $oldTrack = trim((string)($existing['track'] ?? ''));
            $secChanged = ($oldSec !== '' && strtolower($oldSec) !== strtolower((string)$sectionAssignment));
            $trackChanged = ($oldTrack !== '' && strcasecmp($oldTrack, $track) !== 0);
            if ($secChanged || $trackChanged) {
                try {
                    $pdo->prepare("UPDATE academic_records SET teacher_name = NULL WHERE LOWER(TRIM(section_name)) = LOWER(TRIM(?)) AND (? = '' OR LOWER(REPLACE(TRIM(strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))) AND LOWER(TRIM(COALESCE(teacher_name, ''))) = LOWER(TRIM(?))")
                        ->execute([$oldSec, $oldTrack, $oldTrack, (string)($existing['full_name'] ?? '')]);
                } catch (Throwable $e) {}
            }
        }

        if (in_array($role, ['teacher', 'adviser']) && $sectionAssignment !== '' && $track !== '') {
            try {
                $pdo->prepare('UPDATE academic_records SET teacher_name = ? WHERE LOWER(REPLACE(TRIM(strand_code), " ", "")) = LOWER(REPLACE(TRIM(?), " ", "")) AND LOWER(TRIM(section_name)) = LOWER(TRIM(?))')
                    ->execute([$fullName, $track, $sectionAssignment]);
            } catch (Throwable $e) {}
        }

        if (($isTeacherOrMonitorEdit || in_array($existingRoleLower, ['teacher', 'adviser', 'monitor'], true) || $existingSubRoleLower === 'monitor') && function_exists('syncCompanyMonitorStudents')) {
            $touchedCompanies = array_merge(
                parseCompanyAssignmentList((string)($existing['company_assignment'] ?? '')),
                parseCompanyAssignmentList((string)($companyAssignment ?? ''))
            );
            if (!empty($touchedCompanies)) {
                syncCompanyMonitorStudents($pdo, $touchedCompanies);
            }
        }

        $photo = array_key_exists('photo', $input) 
            ? $input['photo'] 
            : (array_key_exists('avatar', $input) ? $input['avatar'] : null);
        if ($photo !== null) {
            $newPhotoVal = ($photo === '' || $photo === '__CLEAR__') ? null : $photo;
            $pdo->prepare('UPDATE users SET photo = ? WHERE id = ?')->execute([$newPhotoVal, $id]);
            if ($role === 'student' || $existing['role'] === 'student') {
                try {
                    $pdo->prepare('UPDATE student_profiles SET photo = ? WHERE user_id = ?')
                        ->execute([$newPhotoVal, $id]);
                } catch (Throwable $e) {}
            }
            if (session_status() === PHP_SESSION_NONE) {
                @session_start();
            }
            if (isset($_SESSION['user']) && (($_SESSION['user']['id'] ?? 0) === $id || ($_SESSION['user']['username'] ?? '') === $username)) {
                $_SESSION['user']['photo'] = $newPhotoVal;
            }
        }

        if ($role === 'student' || $existing['role'] === 'student') {
            $company = trim($input['companyAssignment'] ?? ($input['company_assignment'] ?? ''));
            $track = trim($input['track'] ?? '');
            $teacherId = isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : null);
            $teacherUsername = trim($input['teacherUsername'] ?? ($input['teacher_username'] ?? ''));
            $teacherName = trim($input['teacherName'] ?? ($input['teacher_name'] ?? ''));

            try {
                ensureStudentProfileNameColumns($pdo);
            } catch (Throwable $e) {}

            $stUpd = $pdo->prepare('
                UPDATE student_profiles 
                SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?, suffix = ?,
                    email = ?, contact_number = ?,
                    company_assignment = CASE WHEN ? != "" THEN ? ELSE company_assignment END,
                    track = CASE WHEN ? != "" THEN ? ELSE track END,
                    teacher_id = CASE WHEN ? IS NOT NULL AND ? > 0 THEN ? ELSE teacher_id END,
                    teacher_username = CASE WHEN ? != "" THEN ? ELSE teacher_username END,
                    teacher_name = CASE WHEN ? != "" THEN ? ELSE teacher_name END,
                    status = ?
                WHERE user_id = ? OR id = ? OR email = ? OR full_name = ?
            ');
            $stUpd->execute([
                $fullName,
                $firstName !== '' ? $firstName : null,
                $middleName !== '' ? $middleName : null,
                $lastName !== '' ? $lastName : null,
                $suffix !== '' ? $suffix : null,
                $email !== '' ? $email : "{$username}@tshs.edu.ph",
                $contactNumber !== '' ? $contactNumber : null,
                $company, $company,
                $track, $track,
                $teacherId, $teacherId, $teacherId,
                $teacherUsername, $teacherUsername,
                $teacherName, $teacherName,
                $status === 'active' ? 'active' : 'inactive',
                $id,
                $id,
                $existing['email'],
                $existing['full_name']
            ]);

            // Keep existing Student Information Sheet name in sync with updated student account name
            try {
                $pdo->prepare('
                    UPDATE student_information_sheets sis
                    INNER JOIN student_profiles sp ON sp.id = sis.student_id
                    SET sis.name = ?
                    WHERE sp.user_id = ? OR sp.id = ?
                ')->execute([$fullName, $id, $id]);
            } catch (Throwable $e) {}

            if ($company !== '' && !in_array(strtolower($company), ['not assigned', 'unassigned', 'none', 'null'], true) && function_exists('syncCompanyMonitorStudents')) {
                syncCompanyMonitorStudents($pdo, [$company]);
            }
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        if (isset($_SESSION['user']) && (($_SESSION['user']['id'] ?? 0) === $id || strtolower((string)($_SESSION['user']['username'] ?? '')) === strtolower($username))) {
            $_SESSION['user']['fullName'] = $fullName;
            $_SESSION['user']['full_name'] = $fullName;
            $_SESSION['user']['firstName'] = $firstName !== '' ? $firstName : null;
            $_SESSION['user']['middleName'] = $middleName !== '' ? $middleName : null;
            $_SESSION['user']['lastName'] = $lastName !== '' ? $lastName : null;
            $_SESSION['user']['suffix'] = $suffix !== '' ? $suffix : null;
            $_SESSION['user']['email'] = $email !== '' ? $email : null;
            $_SESSION['user']['contactNumber'] = $contactNumber !== '' ? $contactNumber : null;
        }

        logAudit($pdo, $actor['username'], $actor['userId'], 'Edit Account - ' . $fullName, 'user', $id);

        $stmt = $pdo->prepare('
            SELECT u.*, 
                   sp.lrn AS student_lrn, 
                   sp.track AS student_track, 
                   sp.section AS student_section, 
                   sp.school_year AS student_school_year, 
                   CASE 
                       WHEN u.role = "student" THEN sp.teacher_name
                       ELSE NULL 
                   END AS student_teacher_name,
                   COALESCE(NULLIF(u.photo, ""), NULLIF(sp.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                   COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo
            FROM users u
            LEFT JOIN student_profiles sp ON (
                sp.user_id = u.id 
                OR (u.role = "student" AND (
                    (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                    OR (LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name)))
                    OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND sp.lrn = u.username)
                ))
            )
            LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR sf.username = u.username)
            WHERE u.id = ?
            GROUP BY u.id
        ');
        $stmt->execute([$id]);
        $updatedUser = mapUserRow($stmt->fetch());

        // Check if email dispatch was requested as part of "Send and Save Changes"
        $sendCreds = !empty($input['sendCredentials']) || !empty($input['send_credentials']);
        $explicitReset = !empty($input['resetPassword']) || !empty($input['reset_password']);
        if ($sendCreds && ($password !== '' || $explicitReset)) {
            $targetEmail = trim((string)($updatedUser['email'] ?? ($email ?? '')));
            if (!empty($targetEmail) && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $passwordToSend = $password !== '' ? $password : generateComplexPassword();
                if ($password === '') {
                    persistUserPasswordHash($pdo, $id, password_hash($passwordToSend, PASSWORD_DEFAULT));
                }
                $senderName = $actor['fullName'] ?? ($actor['full_name'] ?? ($actor['username'] ?? 'Work Immersion Coordinator'));
                if ($role === 'student' || ($existing['role'] ?? '') === 'student') {
                    try {
                        $spStmt = $pdo->prepare("SELECT teacher_name FROM student_profiles WHERE user_id = ? OR email = ? LIMIT 1");
                        $spStmt->execute([$id, $targetEmail]);
                        $tName = $spStmt->fetchColumn();
                        if ($tName) $senderName = $tName;
                    } catch (Throwable $e) {}
                }
                $queued = dispatchCredentialsEmailAsync([[
                    'userId'        => $id,
                    'toEmail'       => $targetEmail,
                    'fullName'      => $updatedUser['fullName'] ?? $fullName,
                    'username'      => $updatedUser['username'] ?? $username,
                    'password'      => $passwordToSend,
                    'senderTitle'   => $senderName,
                    'portalUrl'     => buildPortalUrl(),
                    'actorUsername' => $actor['username'] ?? 'admin',
                    'actorUserId'   => $actor['userId'] ?? null,
                    'auditScope'    => 'Account Credentials',
                ]]);
                $updatedUser['emailSent'] = (bool)$queued;
                $updatedUser['emailQueued'] = (bool)$queued;
                $updatedUser['targetEmail'] = $targetEmail;
                logAudit(
                    $pdo,
                    $actor['username'],
                    $actor['userId'],
                    'Send Account Credentials - ' . ($updatedUser['username'] ?? $username),
                    'user',
                    $id,
                    $queued ? 'success' : 'failed',
                    $queued ? "Dispatched credentials to {$targetEmail}" : "Failed to queue credentials"
                );
            }
        }

        jsonSuccess($updatedUser);
    }

    if ($method === 'DELETE') {
        $actor = requireAuth(['admin', 'teacher', 'adviser', 'coordinator', 'monitor']);
        $actor['userId'] = $actor['id'] ?? ($actor['userId'] ?? null);
        $actorRole = strtolower(trim((string)($actor['role'] ?? '')));
        $idParam = $_GET['username'] ?? ($_GET['id'] ?? '');
        if ($idParam === '') {
            $input = getJsonInput();
            $idParam = $input['username'] ?? ($input['id'] ?? '');
        }
        if ($idParam === '') {
            jsonError('Invalid account ID or username.');
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? OR username = ? OR full_name = ? OR email = ?');
        $stmt->execute([is_numeric($idParam) ? (int) $idParam : 0, (string) $idParam, (string) $idParam, (string) $idParam]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $cascadeRes = deleteStudentAccountCascade($pdo, [
                'fullName' => (string)$idParam,
                'email'    => (string)$idParam,
                'username' => (string)$idParam,
                'id'       => is_numeric($idParam) ? (int)$idParam : 0,
            ]);
            jsonSuccess(['deleted' => true, 'alreadyDeleted' => true, 'details' => $cascadeRes]);
        }

        $userId = (int) $existing['id'];
        $targetRole = strtolower(trim((string)$existing['role']));

        if ($actorRole !== 'admin' && $targetRole !== 'student') {
            jsonError('Teachers and advisers are only authorized to delete student accounts.', 403);
        }

        if ($targetRole === 'student') {
            $cascadeRes = deleteStudentAccountCascade($pdo, [
                'userId'   => $userId,
                'username' => $existing['username'] ?? '',
                'email'    => $existing['email'] ?? '',
                'fullName' => $existing['full_name'] ?? '',
            ]);
            logAudit($pdo, $actor['username'], $actor['userId'], 'Delete Account - ' . $existing['full_name'], 'user', $userId);
            jsonSuccess(['deleted' => true, 'details' => $cascadeRes]);
        }

        $targetSubRole = strtolower(trim((string)($existing['sub_role'] ?? '')));
        if (in_array($targetRole, ['teacher', 'adviser', 'teacher_adviser', 'teacher adviser'], true) && $targetSubRole !== 'monitor') {
            $assignedStudentCount = countTeacherAssignedStudents($pdo, $existing);
            if ($assignedStudentCount > 0) {
                $tNameLabel = trim((string)($existing['full_name'] ?? $existing['username'] ?? 'this teacher'));
                jsonError(
                    "Cannot delete teacher '{$tNameLabel}': {$assignedStudentCount} student" . ($assignedStudentCount === 1 ? ' is' : 's are') . " still assigned to this adviser. Please reassign all students to another adviser from the Teacher's Student Roster first.",
                    409,
                    ['code' => 'TEACHER_HAS_STUDENTS', 'studentCount' => $assignedStudentCount]
                );
            }
        }

        if (in_array($targetRole, ['teacher', 'supervisor', 'adviser', 'monitor'], true)) {
            $pdo->prepare('UPDATE evaluations SET evaluator_id = 1 WHERE evaluator_id = ?')
                ->execute([$userId]);
            $pdo->prepare('UPDATE dtr_records SET teacher_id = NULL, teacher_username = NULL WHERE teacher_id = ?')
                ->execute([$userId]);
            $pdo->prepare('UPDATE files SET teacher_id = NULL, teacher_username = NULL WHERE teacher_id = ?')
                ->execute([$userId]);
            clearDeletedTeacherFromAcademicRecords($pdo, $existing);
            deleteNonStudentAccountCascade($pdo, $existing);
        }

        try {
            $pdo->prepare('DELETE FROM notifications WHERE username = ?')
                ->execute([$existing['username']]);
        } catch (Throwable $e) {}

        $delete = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $delete->execute([$userId]);

        logAudit($pdo, $actor['username'], $actor['userId'], 'Delete Account - ' . $existing['full_name'], 'user', $userId);

        jsonSuccess(['deleted' => true]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    jsonError('Database error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
