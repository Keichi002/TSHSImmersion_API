<?php

date_default_timezone_set('Asia/Manila');

function applyCorsHeaders(string $methods = 'GET, POST, PUT, PATCH, DELETE, OPTIONS'): void
{
    $httpOrigin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $configuredRaw = defined('CORS_ORIGIN') ? (string)CORS_ORIGIN : 'http://localhost';
    $allowedOrigins = array_values(array_filter(array_map(
        static fn($item) => rtrim(trim($item), '/'),
        explode(',', $configuredRaw)
    )));

    $allowOriginHeader = $allowedOrigins[0] ?? 'http://localhost';
    if ($httpOrigin !== '') {
        $normalizedHttpOrigin = rtrim($httpOrigin, '/');
        if (preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#i', $normalizedHttpOrigin)) {
            $allowOriginHeader = $httpOrigin;
        } elseif (in_array('*', $allowedOrigins, true) || in_array($normalizedHttpOrigin, $allowedOrigins, true)) {
            $allowOriginHeader = $httpOrigin;
        }
    }

    header('Access-Control-Allow-Origin: ' . $allowOriginHeader);
    header('Access-Control-Allow-Methods: ' . $methods);
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Actor-Username, X-Actor-Id, X-Actor-Role, X-HTTP-Method-Override, Cache-Control, Pragma');
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

function setCorsHeaders(string $methods = 'GET, POST, PUT, PATCH, DELETE, OPTIONS'): void
{
    applyCorsHeaders($methods);
    header('Content-Type: application/json; charset=UTF-8');
}

function checkLoginRateLimit(string $accountIdentifier = ''): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $accKey = strtolower(trim($accountIdentifier));
    // Key by account identifier so rate limit is specific to the account being logged into
    $key = 'login_attempts_' . md5($ip . '_' . ($accKey !== '' ? $accKey : 'global'));

    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = ['count' => 0, 'since' => time()];
    }

    $data = &$_SESSION[$key];
    $windowSeconds = 300; 

    if (time() - $data['since'] > $windowSeconds) {
        $data = ['count' => 0, 'since' => time()];
    }

    return $data['count'] >= 5;
}

function recordFailedLoginAttempt(string $accountIdentifier = ''): void
{
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $accKey = strtolower(trim($accountIdentifier));
    $key = 'login_attempts_' . md5($ip . '_' . ($accKey !== '' ? $accKey : 'global'));

    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = ['count' => 0, 'since' => time()];
    }

    $_SESSION[$key]['count']++;
}

function clearLoginAttempts(string $accountIdentifier = ''): void
{
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $accKey = strtolower(trim($accountIdentifier));
    unset($_SESSION['login_attempts_' . md5($ip . '_' . ($accKey !== '' ? $accKey : 'global'))]);
}

function jsonError(string $message, int $code = 400, array $extra = []): void
{
    http_response_code($code);
    $payload = array_merge(['success' => false, 'error' => $message], $extra);
    echo json_encode($payload);
    exit;
}

function jsonSuccess(mixed $data = null): void
{
    $payload = ['success' => true];
    if ($data !== null) {
        $payload['data'] = $data;
    }
    echo json_encode($payload);
    exit;
}

function getJsonInput(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = $GLOBALS['__RAW_JSON_INPUT__'] ?? file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        $cached = [];
        return $cached;
    }
    $decoded = is_array($raw) ? $raw : json_decode($raw, true);
    $cached = is_array($decoded) ? $decoded : [];
    return $cached;
}

function getClientIp(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function logAudit(
    PDO $pdo,
    string $username,
    ?int $userId,
    string $action,
    ?string $resourceType = null,
    ?int $resourceId = null,
    string $status = 'success',
    ?string $details = null
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, username, action, resource_type, resource_id, status, ip_address, details)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        $username,
        $action,
        $resourceType,
        $resourceId,
        $status,
        getClientIp(),
        $details,
    ]);
}

function startSessionIfNeeded(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
        @session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => $isHttps ? 'None' : 'Lax',
        ]);
        @session_start();
    }
}

function getCurrentUserSession(): ?array
{
    startSessionIfNeeded();
    if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        return $_SESSION['user'];
    }
    return null;
}

function firstNonEmptyString(array $candidates): string
{
    foreach ($candidates as $val) {
        if ($val === null) continue;
        $str = trim((string)$val);
        if ($str !== '') {
            return $str;
        }
    }
    return '';
}

function firstPositiveInt(array $candidates): int
{
    foreach ($candidates as $val) {
        if ($val === null || $val === '') continue;
        $num = (int)$val;
        if ($num > 0) {
            return $num;
        }
    }
    return 0;
}

/**
 * Look up a user row by username/email first, falling back to positive numeric id.
 */
function lookupUserByUsernameOrId(PDO $pdo, string $username, int $id): ?array
{
    $cleanUser = trim($username);
    if ($cleanUser !== '' && strtolower($cleanUser) !== 'guest') {
        $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, section_assignment, track, status FROM users WHERE username = ? OR email = ? LIMIT 1');
        $stmt->execute([$cleanUser, $cleanUser]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, section_assignment, track, status FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }
    return null;
}

function requireAuth(array $allowedRoles = []): array
{
    $checkRoleAllowed = function(string $role, array $allowed): bool {
        if (empty($allowed)) return true;
        $r = strtolower(trim($role));
        $normAllowed = array_map('strtolower', $allowed);
        if (in_array($r, $normAllowed, true)) return true;
        // If 'teacher' is allowed, allow 'monitor', 'adviser', 'supervisor', 'coordinator'
        if (in_array('teacher', $normAllowed, true) && in_array($r, ['teacher', 'adviser', 'monitor', 'supervisor', 'coordinator', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor'], true)) {
            return true;
        }
        // If 'supervisor' is allowed, allow 'supervisor', 'teacher', 'admin', 'monitor', 'adviser'
        if (in_array('supervisor', $normAllowed, true) && in_array($r, ['supervisor', 'teacher', 'admin', 'monitor', 'adviser'], true)) {
            return true;
        }
        return false;
    };

    $input = getJsonInput();
    $user = null;
    $resolvedDbUser = null;

    // Check if request headers or payload explicitly specify an actor
    $actorCandidates = [
        $_SERVER['HTTP_X_ACTOR_USERNAME'] ?? null,
        $input['actorUsername'] ?? null,
        $input['actor_username'] ?? null,
        $_POST['actorUsername'] ?? null,
        $_GET['actorUsername'] ?? null,
    ];
    $actorIdCandidates = [
        $_SERVER['HTTP_X_ACTOR_ID'] ?? null,
        $input['actorId'] ?? null,
        $input['actor_id'] ?? null,
        $_POST['actorId'] ?? null,
        $_GET['actorId'] ?? null,
    ];
    $reqActor = firstNonEmptyString($actorCandidates);
    $reqActorId = firstPositiveInt($actorIdCandidates);

    if (($reqActor !== '' && strtolower($reqActor) !== 'guest') || $reqActorId > 0) {
        try {
            $pdo = getConnection();
            $dbUser = lookupUserByUsernameOrId($pdo, $reqActor, $reqActorId);
            if ($dbUser && $checkRoleAllowed($dbUser['role'], $allowedRoles)) {
                $resolvedDbUser = $dbUser;
                $user = [
                    'id'       => (int)$dbUser['id'],
                    'username' => $dbUser['username'],
                    'role'     => strtolower($dbUser['role'])
                ];
            }
        } catch (Throwable $e) {}
    }

    // Fallback to current PHP session if no explicit actor or if actor didn't resolve
    if (!$user) {
        $sessionUser = getCurrentUserSession();
        if ($sessionUser && $checkRoleAllowed($sessionUser['role'] ?? '', $allowedRoles)) {
            $user = $sessionUser;
        }
    }

    // If still not authorized, check secondary candidates (e.g. form fields, teacher/supervisor fallbacks)
    if (!$user) {
        $normAllowedRoles = array_map('strtolower', $allowedRoles);
        $allowTeacherFallback = in_array('teacher', $normAllowedRoles, true);
        $allowSupervisorFallback = in_array('supervisor', $normAllowedRoles, true);
        $usernameCandidates = [
            $input['username'] ?? null,
            $_POST['username'] ?? null,
            $_GET['username'] ?? null,
        ];
        $idCandidates = [];
        if ($allowTeacherFallback) {
            $usernameCandidates[] = $input['teacher_username'] ?? null;
            $usernameCandidates[] = $input['teacherUsername'] ?? null;
            $usernameCandidates[] = $_POST['teacher_username'] ?? null;
            $usernameCandidates[] = $_POST['teacherUsername'] ?? null;
            $usernameCandidates[] = $_GET['teacher_username'] ?? null;
            $usernameCandidates[] = $_GET['teacherUsername'] ?? null;
            $idCandidates[] = $input['teacher_id'] ?? null;
            $idCandidates[] = $input['teacherId'] ?? null;
            $idCandidates[] = $_POST['teacher_id'] ?? null;
            $idCandidates[] = $_POST['teacherId'] ?? null;
            $idCandidates[] = $_GET['teacher_id'] ?? null;
            $idCandidates[] = $_GET['teacherId'] ?? null;
        }
        if ($allowSupervisorFallback) {
            $usernameCandidates[] = $input['supervisor_username'] ?? null;
            $usernameCandidates[] = $input['supervisorUsername'] ?? null;
            $usernameCandidates[] = $_POST['supervisor_username'] ?? null;
            $usernameCandidates[] = $_POST['supervisorUsername'] ?? null;
            $usernameCandidates[] = $_GET['supervisor_username'] ?? null;
            $usernameCandidates[] = $_GET['supervisorUsername'] ?? null;
            $idCandidates[] = $input['supervisor_id'] ?? null;
            $idCandidates[] = $input['supervisorId'] ?? null;
            $idCandidates[] = $_POST['supervisor_id'] ?? null;
            $idCandidates[] = $_POST['supervisorId'] ?? null;
            $idCandidates[] = $_GET['supervisor_id'] ?? null;
            $idCandidates[] = $_GET['supervisorId'] ?? null;
        }

        $reqUsername = firstNonEmptyString($usernameCandidates);
        $reqUserId = firstPositiveInt($idCandidates);

        if (($reqUsername !== '' && strtolower($reqUsername) !== 'guest') || $reqUserId > 0) {
            try {
                $pdo = getConnection();
                $dbUser = lookupUserByUsernameOrId($pdo, $reqUsername, $reqUserId);
                if ($dbUser && $checkRoleAllowed($dbUser['role'], $allowedRoles)) {
                    $resolvedDbUser = $dbUser;
                    $user = [
                        'id'       => (int)$dbUser['id'],
                        'username' => $dbUser['username'],
                        'role'     => strtolower($dbUser['role'])
                    ];
                }
            } catch (Throwable $e) {}
        }
    }

    if (!$user) {
        $actor = actorFromRequest($input);
        if (!empty($actor['username']) && $actor['username'] !== 'guest') {
            $actorRole = $actor['role'] ?? 'guest';
            if (!empty($allowedRoles) && !$checkRoleAllowed($actorRole, $allowedRoles)) {
                jsonError('Unauthorized access.', 401);
            }
            $user = [
                'id'       => $actor['userId'],
                'username' => $actor['username'],
                'role'     => $actorRole
            ];
        } else {
            jsonError('Authentication required.', 401);
        }
    }

    // Verify account is still active in the database (forces immediate logout when deactivated)
    if ($user && strtolower(trim((string)($user['username'] ?? ''))) !== 'guest') {
        try {
            $liveUser = $resolvedDbUser;
            if (!$liveUser) {
                $statusPdo = getConnection();
                $liveUser = lookupUserByUsernameOrId(
                    $statusPdo,
                    (string)($user['username'] ?? ''),
                    (int)($user['id'] ?? 0)
                );
            }
            if (!$liveUser) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION = [];
                    @session_destroy();
                }
                jsonError(
                    'Your account has been deleted or removed by an administrator. You have been logged out.',
                    403,
                    [
                        'code' => 'ACCOUNT_DELETED',
                        'forceLogout' => true,
                        'accountStatus' => 'deleted'
                    ]
                );
            }
            $liveStatus = strtolower(trim((string)($liveUser['status'] ?? 'active')));
            if ($liveStatus !== 'active') {
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    @session_destroy();
                }
                jsonError(
                    'Your account has been deactivated by an administrator. You have been logged out.',
                    403,
                    [
                        'code' => 'ACCOUNT_DEACTIVATED',
                        'forceLogout' => true,
                        'accountStatus' => $liveStatus
                    ]
                );
            }
        } catch (Throwable $e) {
            // Do not mask auth flow on transient lookup errors
        }
    }

    if (!empty($allowedRoles) && $user && !$checkRoleAllowed($user['role'] ?? '', $allowedRoles)) {
        jsonError('Unauthorized access for this role.', 403);
    }

    // Release PHP session file lock on read-only requests so concurrent fetches & button clicks don't queue
    if (
        session_status() === PHP_SESSION_ACTIVE
        && in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)
    ) {
        @session_write_close();
    }

    return $user ?? ['username' => 'guest', 'role' => 'guest'];
}

function getAuthenticatedStudentUsername(): ?string
{
    $user = getCurrentUserSession();
    if (!$user) return null;
    if (strtolower($user['role'] ?? '') !== 'student') return null;
    return $user['username'] ?? null;
}

function resolveStudentUsername(string $requestedUsername = ''): string
{
    $user = getCurrentUserSession();
    if (!$user) return $requestedUsername;
    $role = strtolower($user['role'] ?? 'guest');
    if ($role === 'student') {
        
        return $user['username'] ?? $requestedUsername;
    }
    
    return $requestedUsername;
}

function actorFromRequest(array $input): array
{
    $sessionUser = getCurrentUserSession();
    $username = firstNonEmptyString([
        $input['actorUsername'] ?? null,
        $_POST['actorUsername'] ?? null,
        $_GET['actorUsername'] ?? null,
        $_SERVER['HTTP_X_ACTOR_USERNAME'] ?? null,
        $sessionUser['username'] ?? null,
        $input['username'] ?? null,
        $_POST['username'] ?? null,
        $_GET['username'] ?? null,
        $input['teacher_username'] ?? null,
        $input['teacherUsername'] ?? null,
        $_GET['teacher_username'] ?? null,
        $_GET['teacherUsername'] ?? null,
        $_POST['teacher_username'] ?? null,
        $_POST['teacherUsername'] ?? null,
    ]);
    if ($username === '') {
        $username = 'guest';
    }
    $role = strtolower(firstNonEmptyString([
        $input['actorRole'] ?? null,
        $_POST['actorRole'] ?? null,
        $_GET['actorRole'] ?? null,
        $_SERVER['HTTP_X_ACTOR_ROLE'] ?? null,
        $sessionUser['role'] ?? null,
        $input['role'] ?? null,
        $_POST['role'] ?? null,
        $_GET['role'] ?? null,
    ]));
    if ($role === '') {
        $hasTeacherHint = !empty($input['teacher_username']) || !empty($input['teacherUsername']) || !empty($_GET['teacher_username']) || !empty($_GET['teacherUsername']) || !empty($_POST['teacher_username']) || !empty($_POST['teacherUsername']);
        $role = $hasTeacherHint ? 'teacher' : 'guest';
    }
    $userId = firstPositiveInt([
        $input['actorId'] ?? null,
        $_POST['actorId'] ?? null,
        $_GET['actorId'] ?? null,
        $sessionUser['id'] ?? null,
        $input['id'] ?? null,
        $_GET['id'] ?? null,
        $_GET['student_id'] ?? null,
        $input['teacher_id'] ?? null,
        $input['teacherId'] ?? null,
        $_GET['teacher_id'] ?? null,
        $_GET['teacherId'] ?? null,
        $_POST['teacher_id'] ?? null,
        $_POST['teacherId'] ?? null,
    ]);
    if ($userId === 0) {
        $userId = null;
    }

    if (($role === 'guest' || $userId === null) && $username !== '' && $username !== 'guest') {
        try {
            $pdo = getConnection();
            $uStmt = $pdo->prepare('SELECT id, role FROM users WHERE username = ? OR email = ? LIMIT 1');
            $uStmt->execute([$username, $username]);
            $uRow = $uStmt->fetch();
            if ($uRow) {
                if ($role === 'guest') $role = strtolower($uRow['role']);
                if ($userId === null) $userId = (int)$uRow['id'];
            }
        } catch (Throwable $e) {}
    }

    return ['username' => $username, 'userId' => $userId, 'role' => $role];
}

function handleDatabaseException(PDOException $e, string $customMessage = 'Database operation failed.'): void
{
    $code = (string)$e->getCode();
    $msg = $e->getMessage();

    if ($code === '23000' || str_contains($msg, 'foreign key constraint fails') || str_contains($msg, '1452') || str_contains($msg, '1451')) {
        if (str_contains($msg, 'Cannot delete or update a parent row') || str_contains($msg, '1451')) {
            jsonError('Cannot delete or modify this record because other active records depend on it (e.g., student assignments, reviews, or logs).', 409);
        }
        jsonError('Cannot complete operation: the referenced user, student profile, or company record does not exist.', 400);
    }

    if ($code === '23000' && (str_contains($msg, 'Duplicate entry') || str_contains($msg, '1062'))) {
        jsonError('A record with this unique identifier or username already exists.', 409);
    }

    jsonError($customMessage . ' (' . $msg . ')', 500);
}

function checkStudentRequirementCompliance(PDO $pdo, string $username, string $studentName = '', int $userId = 0): array
{
    $requiredDocuments = [
        'Application Letter',
        'Resume',
        'Barangay Clearance',
        'Police Clearance',
        "Mayor's Clearance",
        'Medical Certificate',
        'Parent Consent',
        'Industry Assignment'
    ];

    $keys = [];
    if (trim($username) !== '') $keys[] = strtolower(trim($username));
    if (trim($studentName) !== '') $keys[] = strtolower(trim($studentName));
    if ($userId > 0) $keys[] = (string)$userId;
    if (trim($username) !== '' && strpos($username, '@') === false) {
        try {
            $spStmt = $pdo->prepare('SELECT sp.id, sp.user_id, sp.full_name, sp.email FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE LOWER(TRIM(COALESCE(u.username, ""))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(sp.full_name, ""))) = LOWER(TRIM(?)) LIMIT 1');
            $spStmt->execute([$username, $studentName ?: $username]);
            if ($spRow = $spStmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($spRow['id'])) $keys[] = (string)$spRow['id'];
                if (!empty($spRow['user_id'])) $keys[] = (string)$spRow['user_id'];
                if (!empty($spRow['full_name'])) $keys[] = strtolower(trim((string)$spRow['full_name']));
                if (!empty($spRow['email'])) $keys[] = strtolower(trim((string)$spRow['email']));
            }
        } catch (Throwable $e) {}
    }
    $keys = array_values(array_unique(array_filter($keys)));

    $rows = [];
    if (!empty($keys)) {
        $ph = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $pdo->prepare("
            SELECT document_name, file_name, status 
            FROM files 
            WHERE LOWER(TRIM(COALESCE(user_id, ''))) IN ({$ph})
               OR LOWER(TRIM(COALESCE(student_name, ''))) IN ({$ph})
        ");
        $stmt->execute(array_merge($keys, $keys));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $approvedDocs = [];
    foreach ($rows as $row) {
        $status = strtolower(trim($row['status'] ?? ''));
        if ($status === 'approved') {
            $docName = trim($row['document_name'] ?? $row['file_name'] ?? '');
            if ($docName !== '') {
                $approvedDocs[normalizeRequirementDocName($docName)] = true;
            }
        }
    }

    $missing = [];
    $approvedCount = 0;
    foreach ($requiredDocuments as $reqDoc) {
        $normalized = normalizeRequirementDocName($reqDoc);
        if (isset($approvedDocs[$normalized])) {
            $approvedCount++;
        } else {
            $missing[] = $reqDoc;
        }
    }

    $compliant = count($missing) === 0;

    return [
        'compliant' => $compliant,
        'username' => $username,
        'total' => count($requiredDocuments),
        'approved' => $approvedCount,
        'missing' => $missing
    ];
}

function buildPortalUrl(): string
{
    if (defined('PORTAL_URL') && trim((string)PORTAL_URL) !== '') {
        return trim((string)PORTAL_URL);
    }
    $proto = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = dirname($_SERVER['SCRIPT_NAME'] ?? '');
    $base = preg_replace('#/api$#', '/web', str_replace('\\', '/', $path));
    return $proto . '://' . $host . rtrim((string)$base, '/\\') . '/index.html';
}

function sendStudentCredentialsEmail(string $toEmail, string $studentName, string $username, string $password, string $teacherName = 'Teacher Coordinator', string $portalUrl = ''): bool
{
    if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $subject = "TSHS Work Immersion Portal - Account Credentials for " . $studentName;

    if ($portalUrl === '') {
        $portalUrl = buildPortalUrl();
    }

    $htmlContent = '<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Account Credentials</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f1f5f9; margin: 0; padding: 24px; color: #1e293b; }
    .email-container { max-width: 580px; margin: 0 auto; background: #ffffff; border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08); }
    .email-header { background: linear-gradient(135deg, #182f4c 0%, #1e3a5f 100%); color: #ffffff; padding: 28px 24px; text-align: center; }
    .email-header h1 { margin: 0; font-size: 21px; font-weight: 700; letter-spacing: -0.02em; }
    .email-header p { margin: 6px 0 0; font-size: 13px; opacity: 0.9; }
    .email-body { padding: 30px 24px; }
    .greeting { font-size: 16px; font-weight: 700; color: #0f172a; margin-bottom: 12px; }
    .intro-text { font-size: 13.5px; line-height: 1.6; color: #475569; margin-bottom: 20px; }
    .creds-card { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 10px; padding: 18px 20px; margin: 20px 0; }
    .cred-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px dashed #e2e8f0; font-size: 13.5px; }
    .cred-row:last-child { border-bottom: none; }
    .cred-label { color: #64748b; font-weight: 600; font-size: 12.5px; }
    .cred-val { color: #0f172a; font-weight: 700; font-family: monospace; font-size: 14px; }
    .password-val { color: #2563eb; font-size: 15px; letter-spacing: 1px; }
    .action-row { text-align: center; margin: 26px 0 16px; }
    .btn-portal { display: inline-block; background: #182f4c; color: #ffffff !important; padding: 12px 30px; font-size: 14px; font-weight: 700; text-decoration: none; border-radius: 8px; box-shadow: 0 2px 8px rgba(24, 47, 76, 0.25); }
    .note-text { font-size: 12px; color: #64748b; text-align: center; margin-top: 14px; line-height: 1.4; }
    .email-footer { padding: 16px 24px; background: #f8fafc; border-top: 1px solid #e2e8f0; font-size: 11.5px; color: #94a3b8; text-align: center; line-height: 1.5; }
  </style>
</head>
<body>
  <div class="email-container">
    <div class="email-header">
      <h1>Tagoloan Senior High School</h1>
      <p>Work Immersion Management Portal</p>
    </div>
    <div class="email-body">
      <div class="greeting">Hello, ' . htmlspecialchars($studentName) . '!</div>
      <p class="intro-text">
        Your teacher coordinator, <strong>' . htmlspecialchars($teacherName) . '</strong>, has created your student portal account for the TSHS Work Immersion Program. You can now access your immersion portal with the credentials below:
      </p>
      <div class="creds-card">
        <div class="cred-row">
          <span class="cred-label">Login Username:</span>
          <span class="cred-val">' . htmlspecialchars($username) . '</span>
        </div>
        <div class="cred-row">
          <span class="cred-label">Registered Gmail / Email:</span>
          <span class="cred-val">' . htmlspecialchars($toEmail) . '</span>
        </div>
        <div class="cred-row">
          <span class="cred-label">Login Password:</span>
          <span class="cred-val password-val">' . htmlspecialchars($password) . '</span>
        </div>
      </div>
      <div class="action-row">
        <a href="' . htmlspecialchars($portalUrl) . '" class="btn-portal">Open Work Immersion Portal</a>
      </div>
      <p class="note-text">
        Please keep your login credentials secure. Once logged in, you can record daily attendance (DTR), log time in/out, submit learning journals, and upload required immersion documents.
      </p>
    </div>
    <div class="email-footer">
      Tagoloan Senior High School &bull; Senior High School Immersion Department<br>
      This is an automated notification. Please do not reply directly to this email.
    </div>
  </div>
</body>
</html>';

    $mailerFile = __DIR__ . '/lib/SMTPMailer.php';
    if (file_exists($mailerFile)) {
        require_once $mailerFile;
        $mailer = new SMTPMailer();
        $res = $mailer->send($toEmail, $subject, $htmlContent);
        return (bool)($res['success'] ?? false);
    }

    $fromEmail = defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'noreply@tshs.edu.ph';
    $fromName  = defined('MAIL_FROM_NAME')  ? MAIL_FROM_NAME  : 'TSHS Work Immersion';

    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/html; charset=UTF-8',
        'From: ' . $fromName . ' <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'X-Mailer: PHP/' . phpversion()
    ];

    $sent = @mail($toEmail, $subject, $htmlContent, implode("\r\n", $headers));
    return (bool) $sent;
}

/**
 * Permanently delete a student user account, student profile, and associated records across all linked tables.
 * Safety guard: user deletion is strictly scoped to role = 'student'.
 */
function deleteStudentAccountCascade(PDO $pdo, array $target): array
{
    $inputProfileId = isset($target['profileId']) ? (int)$target['profileId'] : (isset($target['profile_id']) ? (int)$target['profile_id'] : (isset($target['id']) && is_numeric($target['id']) ? (int)$target['id'] : 0));
    $inputUserId = isset($target['userId']) ? (int)$target['userId'] : (isset($target['user_id']) ? (int)$target['user_id'] : 0);
    $inputUsername = trim((string)($target['username'] ?? ''));
    $inputEmail = trim((string)($target['email'] ?? ''));
    $inputFullName = trim((string)($target['fullName'] ?? ($target['full_name'] ?? ($target['name'] ?? ''))));
    $inputLrn = trim((string)($target['lrn'] ?? ''));

    // Sets of identifiers to accumulate across multi-pass resolution
    $profileIds = $inputProfileId > 0 ? [$inputProfileId] : [];
    $userIds    = $inputUserId > 0 ? [$inputUserId] : [];
    $usernames  = $inputUsername !== '' ? [$inputUsername] : [];
    $emails     = $inputEmail !== '' ? [$inputEmail] : [];
    $fullNames  = $inputFullName !== '' ? [$inputFullName] : [];
    $lrns       = $inputLrn !== '' ? [$inputLrn] : [];

    if (isset($target['id']) && is_numeric($target['id'])) {
        $rawNum = (int)$target['id'];
        if ($rawNum > 0) {
            $profileIds[] = $rawNum;
            try {
                $st = $pdo->prepare("SELECT id FROM users WHERE id = ? AND LOWER(TRIM(role)) = 'student' LIMIT 1");
                $st->execute([$rawNum]);
                if ($st->fetchColumn()) {
                    $userIds[] = $rawNum;
                }
            } catch (Throwable $e) {}
        }
    }

    // Multi-pass resolution: resolve connected identifiers across student_profiles and users
    for ($pass = 0; $pass < 3; $pass++) {
        $beforeHash = md5(json_encode([$profileIds, $userIds, $usernames, $emails, $fullNames, $lrns]));

        // 1. Resolve student_profiles rows
        $profileConds = [];
        $profileParams = [];
        if (!empty($profileIds)) {
            $ph = implode(',', array_fill(0, count($profileIds), '?'));
            $profileConds[] = "id IN ({$ph})";
            $profileParams = array_merge($profileParams, $profileIds);
        }
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $profileConds[] = "user_id IN ({$ph})";
            $profileParams = array_merge($profileParams, $userIds);
        }
        if (!empty($lrns)) {
            $ph = implode(',', array_fill(0, count($lrns), '?'));
            $profileConds[] = "lrn IN ({$ph})";
            $profileParams = array_merge($profileParams, $lrns);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $profileConds[] = "LOWER(TRIM(email)) IN ({$ph})";
            $profileParams = array_merge($profileParams, $emails);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $profileConds[] = "LOWER(TRIM(full_name)) IN ({$ph})";
            $profileParams = array_merge($profileParams, $fullNames);
        }

        if (!empty($profileConds)) {
            try {
                $sql = "SELECT id, user_id, full_name, lrn, email FROM student_profiles WHERE " . implode(' OR ', $profileConds);
                $st = $pdo->prepare($sql);
                $st->execute($profileParams);
                while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                    $pId = (int)$row['id'];
                    if ($pId > 0) $profileIds[] = $pId;
                    if (!empty($row['user_id'])) $userIds[] = (int)$row['user_id'];
                    if (!empty($row['lrn'])) $lrns[] = trim((string)$row['lrn']);
                    if (!empty($row['full_name'])) $fullNames[] = trim((string)$row['full_name']);
                    if (!empty($row['email'])) $emails[] = trim((string)$row['email']);
                }
            } catch (Throwable $e) {}
        }

        // 2. Resolve users rows (strictly role = 'student')
        $userConds = [];
        $userParams = [];
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $userConds[] = "id IN ({$ph})";
            $userParams = array_merge($userParams, $userIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $userConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $userParams = array_merge($userParams, $usernames);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $userConds[] = "LOWER(TRIM(email)) IN ({$ph})";
            $userParams = array_merge($userParams, $emails);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $userConds[] = "LOWER(TRIM(full_name)) IN ({$ph})";
            $userParams = array_merge($userParams, $fullNames);

            $guessed = [];
            foreach ($fullNames as $fn) {
                $g1 = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '.', $fn), '.'));
                $g2 = strtolower(str_replace(' ', '', $fn));
                if ($g1 !== '') $guessed[] = $g1;
                if ($g2 !== '') $guessed[] = $g2;
            }
            if (!empty($guessed)) {
                $gPh = implode(',', array_fill(0, count($guessed), 'LOWER(TRIM(?))'));
                $userConds[] = "LOWER(TRIM(username)) IN ({$gPh})";
                $userParams = array_merge($userParams, $guessed);
            }
        }

        if (!empty($userConds)) {
            try {
                $sql = "SELECT id, username, full_name, email FROM users WHERE LOWER(TRIM(role)) = 'student' AND (" . implode(' OR ', $userConds) . ")";
                $st = $pdo->prepare($sql);
                $st->execute($userParams);
                while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                    $uId = (int)$row['id'];
                    if ($uId > 0) $userIds[] = $uId;
                    if (!empty($row['username'])) $usernames[] = trim((string)$row['username']);
                    if (!empty($row['full_name'])) $fullNames[] = trim((string)$row['full_name']);
                    if (!empty($row['email'])) $emails[] = trim((string)$row['email']);
                }
            } catch (Throwable $e) {}
        }

        // Deduplicate
        $profileIds = array_values(array_unique(array_filter($profileIds, fn($v) => $v > 0)));
        $userIds    = array_values(array_unique(array_filter($userIds, fn($v) => $v > 0)));
        $usernames  = array_values(array_unique(array_filter(array_map('trim', $usernames), fn($v) => $v !== '')));
        $emails     = array_values(array_unique(array_filter(array_map('trim', $emails), fn($v) => $v !== '')));
        $fullNames  = array_values(array_unique(array_filter(array_map('trim', $fullNames), fn($v) => $v !== '')));
        $lrns       = array_values(array_unique(array_filter(array_map('trim', $lrns), fn($v) => $v !== '')));

        $afterHash = md5(json_encode([$profileIds, $userIds, $usernames, $emails, $fullNames, $lrns]));
        if ($beforeHash === $afterHash) {
            break;
        }
    }

    // Critical security guard: ensure userIds are strictly student role
    if (!empty($userIds)) {
        $uPh = implode(',', array_fill(0, count($userIds), '?'));
        $st = $pdo->prepare("SELECT id FROM users WHERE id IN ({$uPh}) AND LOWER(TRIM(role)) = 'student'");
        $st->execute($userIds);
        $userIds = array_values(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }

    $allStudentIds = array_values(array_unique(array_merge($profileIds, $userIds)));

    $execSafe = function (string $sql, array $params = []) use ($pdo): int {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            return $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    };

    $prevFk = $pdo->query("SELECT @@FOREIGN_KEY_CHECKS")->fetchColumn();
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

        // 1. activity_attachments & activity_submissions
        if (!empty($allStudentIds) || !empty($usernames) || !empty($fullNames)) {
            $subConds = [];
            $subParams = [];
            if (!empty($allStudentIds)) {
                $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
                $subConds[] = "student_id IN ({$ph})";
                $subParams = array_merge($subParams, $allStudentIds);
            }
            if (!empty($usernames)) {
                $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
                $subConds[] = "LOWER(TRIM(student_username)) IN ({$ph})";
                $subParams = array_merge($subParams, $usernames);
            }
            $subIds = [];
            if (!empty($subConds)) {
                try {
                    $st = $pdo->prepare("SELECT id FROM activity_submissions WHERE " . implode(' OR ', $subConds));
                    $st->execute($subParams);
                    $subIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                } catch (Throwable $e) {}
            }
            if (!empty($fullNames)) {
                $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
                try {
                    $st = $pdo->prepare("SELECT id FROM activity_submissions WHERE LOWER(TRIM(student_name)) IN ({$ph})");
                    $st->execute($fullNames);
                    $subIds = array_values(array_unique(array_merge($subIds, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
                } catch (Throwable $e) {}
            }
            if (!empty($subIds)) {
                $ph = implode(',', array_fill(0, count($subIds), '?'));
                $execSafe("DELETE FROM activity_attachments WHERE submission_id IN ({$ph})", $subIds);
            }
            if (!empty($subConds)) {
                $execSafe("DELETE FROM activity_submissions WHERE " . implode(' OR ', $subConds), $subParams);
            }
            if (!empty($fullNames)) {
                $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
                $execSafe("DELETE FROM activity_submissions WHERE LOWER(TRIM(student_name)) IN ({$ph})", $fullNames);
            }
        }

        // 2. flagged_attendance & dtr_records
        $dtrConds = [];
        $dtrParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $dtrConds[] = "student_id IN ({$ph})";
            $dtrParams = array_merge($dtrParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $dtrConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $dtrParams = array_merge($dtrParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $dtrConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $dtrParams = array_merge($dtrParams, $fullNames);
        }
        if (!empty($lrns)) {
            $ph = implode(',', array_fill(0, count($lrns), '?'));
            $dtrConds[] = "lrn IN ({$ph})";
            $dtrParams = array_merge($dtrParams, $lrns);
        }
        if (!empty($dtrConds)) {
            $dtrIds = [];
            try {
                $st = $pdo->prepare("SELECT id FROM dtr_records WHERE " . implode(' OR ', $dtrConds));
                $st->execute($dtrParams);
                $dtrIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            } catch (Throwable $e) {}

            $flaggedConds = [];
            $flaggedParams = [];
            if (!empty($dtrIds)) {
                $ph = implode(',', array_fill(0, count($dtrIds), '?'));
                $flaggedConds[] = "dtr_record_id IN ({$ph})";
                $flaggedParams = array_merge($flaggedParams, $dtrIds);
            }
            if (!empty($allStudentIds)) {
                $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
                $flaggedConds[] = "student_id IN ({$ph})";
                $flaggedParams = array_merge($flaggedParams, $allStudentIds);
            }
            if (!empty($usernames)) {
                $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
                $flaggedConds[] = "LOWER(TRIM(username)) IN ({$ph})";
                $flaggedParams = array_merge($flaggedParams, $usernames);
            }
            if (!empty($fullNames)) {
                $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
                $flaggedConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
                $flaggedParams = array_merge($flaggedParams, $fullNames);
            }
            if (!empty($flaggedConds)) {
                $execSafe("DELETE FROM flagged_attendance WHERE " . implode(' OR ', $flaggedConds), $flaggedParams);
            }
            $execSafe("DELETE FROM dtr_records WHERE " . implode(' OR ', $dtrConds), $dtrParams);
        }

        // 3. evaluations
        $evalConds = [];
        $evalParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $evalConds[] = "student_id IN ({$ph})";
            $evalParams = array_merge($evalParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $evalConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $evalParams = array_merge($evalParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $evalConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $evalParams = array_merge($evalParams, $fullNames);
        }
        if (!empty($evalConds)) {
            $execSafe("DELETE FROM evaluations WHERE " . implode(' OR ', $evalConds), $evalParams);
        }

        // 4. files
        $fileConds = [];
        $fileParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $fileConds[] = "student_id IN ({$ph})";
            $fileParams = array_merge($fileParams, $allStudentIds);
        }
        $fileUserMatches = array_values(array_unique(array_merge($usernames, $emails, array_map('strval', $userIds))));
        if (!empty($fileUserMatches)) {
            $ph = implode(',', array_fill(0, count($fileUserMatches), 'LOWER(TRIM(?))'));
            $fileConds[] = "LOWER(TRIM(user_id)) IN ({$ph})";
            $fileParams = array_merge($fileParams, $fileUserMatches);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $fileConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $fileParams = array_merge($fileParams, $fullNames);
        }
        if (!empty($fileConds)) {
            $execSafe("DELETE FROM files WHERE " . implode(' OR ', $fileConds), $fileParams);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM files WHERE LOWER(TRIM(username)) IN ({$ph})", $usernames);
        }

        // 5. late_time_in_reasons
        $lateConds = [];
        $lateParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $lateConds[] = "student_id IN ({$ph})";
            $lateParams = array_merge($lateParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $lateConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $lateParams = array_merge($lateParams, $usernames);
        }
        if (!empty($lateConds)) {
            $execSafe("DELETE FROM late_time_in_reasons WHERE " . implode(' OR ', $lateConds), $lateParams);
        }

        // 6. student_assignments
        $assignConds = [];
        $assignParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $assignConds[] = "student_id IN ({$ph})";
            $assignParams = array_merge($assignParams, $allStudentIds);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $assignConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $assignParams = array_merge($assignParams, $fullNames);
        }
        if (!empty($assignConds)) {
            $execSafe("DELETE FROM student_assignments WHERE " . implode(' OR ', $assignConds), $assignParams);
        }

        // 7. student_faces
        $facesConds = [];
        $facesParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $facesConds[] = "student_id IN ({$ph})";
            $facesParams = array_merge($facesParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $facesConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $facesParams = array_merge($facesParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $facesConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $facesParams = array_merge($facesParams, $fullNames);
        }
        if (!empty($facesConds)) {
            $execSafe("DELETE FROM student_faces WHERE " . implode(' OR ', $facesConds), $facesParams);
        }

        // 8. student_information_sheets
        $sisConds = [];
        $sisParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $sisConds[] = "student_id IN ({$ph})";
            $sisParams = array_merge($sisParams, $allStudentIds);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $sisConds[] = "LOWER(TRIM(name)) IN ({$ph})";
            $sisParams = array_merge($sisParams, $fullNames);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $sisConds[] = "LOWER(TRIM(email_address)) IN ({$ph})";
            $sisParams = array_merge($sisParams, $emails);
        }
        if (!empty($sisConds)) {
            $execSafe("DELETE FROM student_information_sheets WHERE " . implode(' OR ', $sisConds), $sisParams);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM student_information_sheets WHERE LOWER(TRIM(username)) IN ({$ph})", $usernames);
        }
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $execSafe("DELETE FROM student_information_sheets WHERE user_id IN ({$ph})", $userIds);
        }

        // 9. supervisor_feedback
        $feedConds = [];
        $feedParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $feedConds[] = "student_id IN ({$ph})";
            $feedParams = array_merge($feedParams, $allStudentIds);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $feedConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $feedParams = array_merge($feedParams, $fullNames);
        }
        if (!empty($feedConds)) {
            $execSafe("DELETE FROM supervisor_feedback WHERE " . implode(' OR ', $feedConds), $feedParams);
        }

        // 10. accomplishment_reports
        $arConds = [];
        $arParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $arConds[] = "student_id IN ({$ph})";
            $arParams = array_merge($arParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $arConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $arParams = array_merge($arParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $arConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $arParams = array_merge($arParams, $fullNames);
        }
        if (!empty($arConds)) {
            $execSafe("DELETE FROM accomplishment_reports WHERE " . implode(' OR ', $arConds), $arParams);
        }

        // 11. accomplishment_journals
        $ajConds = [];
        $ajParams = [];
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $ajConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $ajParams = array_merge($ajParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $ajConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $ajParams = array_merge($ajParams, $fullNames);
        }
        if (!empty($ajConds)) {
            $execSafe("DELETE FROM accomplishment_journals WHERE " . implode(' OR ', $ajConds), $ajParams);
        }
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $execSafe("DELETE FROM accomplishment_journals WHERE student_id IN ({$ph})", $allStudentIds);
        }

        // 12. absence_reasons
        $absConds = [];
        $absParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $absConds[] = "student_id IN ({$ph})";
            $absParams = array_merge($absParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $absConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $absParams = array_merge($absParams, $usernames);
        }
        if (!empty($absConds)) {
            $execSafe("DELETE FROM absence_reasons WHERE " . implode(' OR ', $absConds), $absParams);
        }

        // 13. attendance
        $attConds = [];
        $attParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $attConds[] = "student_id IN ({$ph})";
            $attParams = array_merge($attParams, $allStudentIds);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $attConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $attParams = array_merge($attParams, $fullNames);
        }
        if (!empty($attConds)) {
            $execSafe("DELETE FROM attendance WHERE " . implode(' OR ', $attConds), $attParams);
        }

        // 14. company_transfers
        $transConds = [];
        $transParams = [];
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $transConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $transParams = array_merge($transParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $transConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $transParams = array_merge($transParams, $fullNames);
        }
        if (!empty($transConds)) {
            $execSafe("DELETE FROM company_transfers WHERE " . implode(' OR ', $transConds), $transParams);
        }

        // 15. final_grades
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $execSafe("DELETE FROM final_grades WHERE student_id IN ({$ph})", $allStudentIds);
        }

        // 16. portfolio_activities
        $paConds = [];
        $paParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $paConds[] = "student_id IN ({$ph})";
            $paParams = array_merge($paParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $paConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $paParams = array_merge($paParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $paConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $paParams = array_merge($paParams, $fullNames);
        }
        if (!empty($paConds)) {
            $execSafe("DELETE FROM portfolio_activities WHERE " . implode(' OR ', $paConds), $paParams);
        }

        // 17. portfolio_clearances
        $pcConds = [];
        $pcParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $pcConds[] = "student_id IN ({$ph})";
            $pcParams = array_merge($pcParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $pcConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $pcParams = array_merge($pcParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $pcConds[] = "LOWER(TRIM(student_name)) IN ({$ph})";
            $pcParams = array_merge($pcParams, $fullNames);
        }
        if (!empty($pcConds)) {
            $execSafe("DELETE FROM portfolio_clearances WHERE " . implode(' OR ', $pcConds), $pcParams);
        }

        // 18. portfolio_reflections
        $prConds = [];
        $prParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $prConds[] = "student_id IN ({$ph})";
            $prParams = array_merge($prParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $prConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $prParams = array_merge($prParams, $usernames);
        }
        if (!empty($prConds)) {
            $execSafe("DELETE FROM portfolio_reflections WHERE " . implode(' OR ', $prConds), $prParams);
        }

        // 19. student_job_descriptions
        $jdConds = [];
        $jdParams = [];
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $jdConds[] = "student_id IN ({$ph})";
            $jdParams = array_merge($jdParams, $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $jdConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $jdParams = array_merge($jdParams, $usernames);
        }
        if (!empty($jdConds)) {
            $execSafe("DELETE FROM student_job_descriptions WHERE " . implode(' OR ', $jdConds), $jdParams);
        }

        // 20. student_roster_imports
        $riConds = [];
        $riParams = [];
        if (!empty($lrns)) {
            $ph = implode(',', array_fill(0, count($lrns), '?'));
            $riConds[] = "lrn IN ({$ph})";
            $riParams = array_merge($riParams, $lrns);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $riConds[] = "LOWER(TRIM(full_name)) IN ({$ph})";
            $riParams = array_merge($riParams, $fullNames);
        }
        if (!empty($riConds)) {
            $execSafe("DELETE FROM student_roster_imports WHERE " . implode(' OR ', $riConds), $riParams);
        }

        // 21. student_teacher_assignments
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $execSafe("DELETE FROM student_teacher_assignments WHERE student_id IN ({$ph})", $allStudentIds);
        }

        // 22. supervisor_evaluations
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $execSafe("DELETE FROM supervisor_evaluations WHERE student_id IN ({$ph})", $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM supervisor_evaluations WHERE LOWER(TRIM(username)) IN ({$ph})", $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM supervisor_evaluations WHERE LOWER(TRIM(student_name)) IN ({$ph})", $fullNames);
        }

        // 23. teacher_evaluations
        if (!empty($allStudentIds)) {
            $ph = implode(',', array_fill(0, count($allStudentIds), '?'));
            $execSafe("DELETE FROM teacher_evaluations WHERE student_id IN ({$ph})", $allStudentIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM teacher_evaluations WHERE LOWER(TRIM(username)) IN ({$ph})", $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM teacher_evaluations WHERE LOWER(TRIM(student_name)) IN ({$ph})", $fullNames);
        }

        // 23b. login_attempts & extra email/username cleanups
        $loginKeys = array_values(array_unique(array_merge($usernames, $emails)));
        if (!empty($loginKeys)) {
            $ph = implode(',', array_fill(0, count($loginKeys), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM login_attempts WHERE LOWER(TRIM(username)) IN ({$ph})", $loginKeys);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM student_roster_imports WHERE LOWER(TRIM(email)) IN ({$ph})", $emails);
            $execSafe("DELETE FROM student_faces WHERE LOWER(TRIM(email)) IN ({$ph})", $emails);
        }

        // 24. announcement_recipients
        $arConds = [];
        $arParams = [];
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $arConds[] = "user_id IN ({$ph})";
            $arParams = array_merge($arParams, $userIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $arConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $arParams = array_merge($arParams, $usernames);
        }
        if (!empty($arConds)) {
            $execSafe("DELETE FROM announcement_recipients WHERE " . implode(' OR ', $arConds), $arParams);
        }

        // 25. notifications
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM notifications WHERE LOWER(TRIM(username)) IN ({$ph})", $usernames);
        }

        // 26. student_profiles
        $deletedProfile = false;
        $spConds = [];
        $spParams = [];
        if (!empty($profileIds)) {
            $ph = implode(',', array_fill(0, count($profileIds), '?'));
            $spConds[] = "id IN ({$ph})";
            $spParams = array_merge($spParams, $profileIds);
        }
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $spConds[] = "user_id IN ({$ph})";
            $spParams = array_merge($spParams, $userIds);
        }
        if (!empty($lrns)) {
            $ph = implode(',', array_fill(0, count($lrns), '?'));
            $spConds[] = "lrn IN ({$ph})";
            $spParams = array_merge($spParams, $lrns);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $spConds[] = "LOWER(TRIM(full_name)) IN ({$ph})";
            $spParams = array_merge($spParams, $fullNames);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $spConds[] = "LOWER(TRIM(email)) IN ({$ph})";
            $spParams = array_merge($spParams, $emails);
        }
        if (!empty($spConds)) {
            $deletedProfile = ($execSafe("DELETE FROM student_profiles WHERE " . implode(' OR ', $spConds), $spParams) > 0);
        }

        // 27. users (STRICTLY role = 'student')
        $deletedUser = false;
        $uConds = [];
        $uParams = [];
        if (!empty($userIds)) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $uConds[] = "id IN ({$ph})";
            $uParams = array_merge($uParams, $userIds);
        }
        if (!empty($usernames)) {
            $ph = implode(',', array_fill(0, count($usernames), 'LOWER(TRIM(?))'));
            $uConds[] = "LOWER(TRIM(username)) IN ({$ph})";
            $uParams = array_merge($uParams, $usernames);
        }
        if (!empty($fullNames)) {
            $ph = implode(',', array_fill(0, count($fullNames), 'LOWER(TRIM(?))'));
            $uConds[] = "LOWER(TRIM(full_name)) IN ({$ph})";
            $uParams = array_merge($uParams, $fullNames);
        }
        if (!empty($emails)) {
            $ph = implode(',', array_fill(0, count($emails), 'LOWER(TRIM(?))'));
            $uConds[] = "LOWER(TRIM(email)) IN ({$ph})";
            $uParams = array_merge($uParams, $emails);
        }
        if (!empty($uConds)) {
            $deletedUser = ($execSafe("DELETE FROM users WHERE LOWER(TRIM(role)) = 'student' AND (" . implode(' OR ', $uConds) . ")", $uParams) > 0);
        }

        return [
            'profileIds'     => $profileIds,
            'userIds'        => $userIds,
            'usernames'      => $usernames,
            'fullNames'      => $fullNames,
            'emails'         => $emails,
            'lrns'           => $lrns,
            'deletedProfile' => $deletedProfile,
            'deletedUser'    => $deletedUser,
        ];
    } finally {
        $restoreVal = ($prevFk === '0' || $prevFk === 0) ? '0' : '1';
        try { $pdo->exec("SET FOREIGN_KEY_CHECKS = {$restoreVal}"); } catch (Throwable $e) {}
    }
}

/**
 * Permanently wipe all operational records belonging to a deleted non-student user
 * (teacher, adviser, monitor, supervisor) so re-creating an account with the same
 * username, email, or name starts completely fresh with no leftover data.
 */
function deleteNonStudentAccountCascade(PDO $pdo, array $userRow): void
{
    $uId = (int)($userRow['id'] ?? 0);
    $uUsername = trim((string)($userRow['username'] ?? ''));
    $uEmail = trim((string)($userRow['email'] ?? ''));
    $uFullName = trim((string)($userRow['full_name'] ?? ($userRow['fullName'] ?? '')));

    $execSafe = function (string $sql, array $params = []) use ($pdo): int {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            return $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    };

    $deleteTeacherActivitiesByIds = function (array $ids) use ($pdo, $execSafe): void {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
        if (empty($ids)) return;
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            $subSt = $pdo->prepare("SELECT id FROM activity_submissions WHERE activity_id IN ({$ph})");
            $subSt->execute($ids);
            $subIds = array_map('intval', $subSt->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($subIds)) {
                $sph = implode(',', array_fill(0, count($subIds), '?'));
                $execSafe("DELETE FROM activity_attachments WHERE submission_id IN ({$sph})", $subIds);
            }
        } catch (Throwable $e) {}
        $execSafe("DELETE FROM activity_submissions WHERE activity_id IN ({$ph})", $ids);
        $execSafe("DELETE FROM teacher_activities WHERE id IN ({$ph})", $ids);
    };

    $deleteMoaSubmissionsByWhere = function (string $whereSql, array $params) use ($pdo, $execSafe): void {
        try {
            $st = $pdo->prepare("SELECT file_path FROM moa_submissions WHERE {$whereSql}");
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $fp) {
                $bn = basename((string)$fp);
                if ($bn !== '') {
                    $disk = __DIR__ . '/uploads/moas/' . $bn;
                    if (is_file($disk)) {
                        @unlink($disk);
                    }
                }
            }
        } catch (Throwable $e) {}
        $execSafe("DELETE FROM moa_submissions WHERE {$whereSql}", $params);
    };

    // By numeric user ID (separate single-column queries so missing columns never abort sibling cleanups)
    if ($uId > 0) {
        $execSafe('DELETE FROM supervisor_verifications WHERE supervisor_user_id = ?', [$uId]);
        $execSafe('DELETE FROM supervisor_profiles WHERE user_id = ?', [$uId]);
        $execSafe('DELETE FROM supervisor_verification_audit_logs WHERE actor_user_id = ?', [$uId]);
        $execSafe('DELETE FROM partner_supervisors WHERE supervisor_user_id = ?', [$uId]);
        $execSafe('DELETE FROM student_roster_imports WHERE teacher_id = ?', [$uId]);
        $execSafe('DELETE FROM announcement_recipients WHERE user_id = ?', [$uId]);
        $execSafe('DELETE FROM notifications WHERE user_id = ?', [$uId]);
        $deleteMoaSubmissionsByWhere('sender_id = ?', [$uId]);
        $deleteMoaSubmissionsByWhere('received_by_id = ?', [$uId]);

        try {
            $actSt = $pdo->prepare('SELECT id FROM teacher_activities WHERE teacher_id = ?');
            $actSt->execute([$uId]);
            $deleteTeacherActivitiesByIds($actSt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {}

        try {
            $annSt = $pdo->prepare('SELECT id FROM announcements WHERE author_id = ?');
            $annSt->execute([$uId]);
            $annIds = array_map('intval', $annSt->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($annIds)) {
                $ph = implode(',', array_fill(0, count($annIds), '?'));
                $execSafe("DELETE FROM announcement_recipients WHERE announcement_id IN ({$ph})", $annIds);
                $execSafe("DELETE FROM announcements WHERE id IN ({$ph})", $annIds);
            }
        } catch (Throwable $e) {}
    }

    // By username
    if ($uUsername !== '') {
        $execSafe('DELETE FROM supervisor_profiles WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM supervisor_verification_audit_logs WHERE LOWER(TRIM(actor_username)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM student_roster_imports WHERE LOWER(TRIM(teacher_username)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM announcement_recipients WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM announcements WHERE LOWER(TRIM(created_by)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM notifications WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))', [$uUsername]);
        $execSafe('DELETE FROM login_attempts WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))', [$uUsername]);
        $deleteMoaSubmissionsByWhere('LOWER(TRIM(sender_username)) = LOWER(TRIM(?))', [$uUsername]);
        $deleteMoaSubmissionsByWhere('LOWER(TRIM(received_by_username)) = LOWER(TRIM(?))', [$uUsername]);

        try {
            $actSt = $pdo->prepare('SELECT id FROM teacher_activities WHERE LOWER(TRIM(teacher_username)) = LOWER(TRIM(?))');
            $actSt->execute([$uUsername]);
            $deleteTeacherActivitiesByIds($actSt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {}
    }

    // By email
    if ($uEmail !== '') {
        $execSafe('DELETE FROM supervisor_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))', [$uEmail]);
        $execSafe('DELETE FROM login_attempts WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))', [$uEmail]);
    }

    // By full name (only safe exact matches where no other user owns the record)
    if ($uFullName !== '') {
        $execSafe('DELETE FROM moa_submissions WHERE sender_id IS NULL AND LOWER(TRIM(sender_name)) = LOWER(TRIM(?))', [$uFullName]);
    }
}

/**
 * Purge orphaned historical operational data left behind by previously deleted accounts
 * right before or after creating a brand-new user account/profile, so re-adding a deleted
 * user always begins with an empty, clean slate.
 */
function purgeOrphanedDataForNewUser(PDO $pdo, string $role, array $ident): void
{
    $normRole = strtolower(trim($role));
    $excludeUserId = (int)($ident['userId'] ?? ($ident['id'] ?? 0));
    $excludeProfileId = (int)($ident['profileId'] ?? 0);
    $username = trim((string)($ident['username'] ?? ''));
    $email = trim((string)($ident['email'] ?? ''));
    $fullName = trim((string)($ident['fullName'] ?? ($ident['full_name'] ?? '')));
    $lrn = trim((string)($ident['lrn'] ?? ''));

    $execSafe = function (string $sql, array $params = []) use ($pdo): int {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            return $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    };

    if ($normRole === 'student') {
        // Safety: do not touch anything if another active student user shares this exact username/email
        try {
            $chk = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(role)) = 'student' AND id != ? AND ((? != '' AND LOWER(TRIM(username)) = LOWER(TRIM(?))) OR (? != '' AND LOWER(TRIM(email)) = LOWER(TRIM(?)))) LIMIT 1");
            $chk->execute([$excludeUserId, $username, $username, $email, $email]);
            if ($chk->fetchColumn()) {
                return;
            }
        } catch (Throwable $e) {}

        $uKeys = array_values(array_unique(array_filter([$username, $email], fn($v) => $v !== '')));
        if (!empty($uKeys)) {
            $ph = implode(',', array_fill(0, count($uKeys), 'LOWER(TRIM(?))'));
            $execSafe("DELETE FROM dtr_records WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM flagged_attendance WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM evaluations WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM supervisor_evaluations WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM teacher_evaluations WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM files WHERE LOWER(TRIM(user_id)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM files WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM late_time_in_reasons WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM absence_reasons WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM student_faces WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM student_information_sheets WHERE LOWER(TRIM(email_address)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM student_information_sheets WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM accomplishment_reports WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM accomplishment_journals WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM company_transfers WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM portfolio_activities WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM portfolio_clearances WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM portfolio_reflections WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM student_job_descriptions WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM activity_submissions WHERE LOWER(TRIM(student_username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM announcement_recipients WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM notifications WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
            $execSafe("DELETE FROM login_attempts WHERE LOWER(TRIM(username)) IN ({$ph})", $uKeys);
        }
        if ($fullName !== '') {
            // Only purge name-matched rows whose student_id/user_id is NOT an existing active student profile/user
            $execSafe("DELETE FROM dtr_records WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM files WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM accomplishment_journals WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (username IS NULL OR LOWER(TRIM(username)) NOT IN (SELECT LOWER(TRIM(username)) FROM users WHERE id != ? AND role = 'student'))", [$fullName, $excludeUserId]);
            $execSafe("DELETE FROM accomplishment_reports WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM student_information_sheets WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM evaluations WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM supervisor_evaluations WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM teacher_evaluations WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM supervisor_feedback WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM activity_submissions WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM flagged_attendance WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM student_faces WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM company_transfers WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (username IS NULL OR LOWER(TRIM(username)) NOT IN (SELECT LOWER(TRIM(username)) FROM users WHERE id != ? AND role = 'student'))", [$fullName, $excludeUserId]);
            $execSafe("DELETE FROM portfolio_activities WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM portfolio_clearances WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM portfolio_reflections WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
            $execSafe("DELETE FROM student_job_descriptions WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(?)) AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$fullName, $excludeProfileId]);
        }
        if ($lrn !== '') {
            $execSafe("DELETE FROM dtr_records WHERE lrn = ? AND (student_id IS NULL OR student_id NOT IN (SELECT id FROM student_profiles WHERE id != ?))", [$lrn, $excludeProfileId]);
        }
        return;
    }

    // Non-student roles (teacher, adviser, monitor, supervisor)
    // Safety: do not touch anything if another active user shares this exact username/email
    try {
        $chk = $pdo->prepare("SELECT id FROM users WHERE id != ? AND ((? != '' AND LOWER(TRIM(username)) = LOWER(TRIM(?))) OR (? != '' AND LOWER(TRIM(email)) = LOWER(TRIM(?)))) LIMIT 1");
        $chk->execute([$excludeUserId, $username, $username, $email, $email]);
        if ($chk->fetchColumn()) {
            return;
        }
    } catch (Throwable $e) {}

    if ($username !== '') {
        $execSafe("DELETE FROM supervisor_profiles WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM supervisor_verification_audit_logs WHERE LOWER(TRIM(actor_username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM moa_submissions WHERE LOWER(TRIM(sender_username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM moa_submissions WHERE LOWER(TRIM(received_by_username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM student_roster_imports WHERE LOWER(TRIM(teacher_username)) = LOWER(TRIM(?))", [$username]);
        try {
            $actSt = $pdo->prepare("SELECT id FROM teacher_activities WHERE LOWER(TRIM(teacher_username)) = LOWER(TRIM(?))");
            $actSt->execute([$username]);
            $actIds = array_map('intval', $actSt->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($actIds)) {
                $ph = implode(',', array_fill(0, count($actIds), '?'));
                $subSt = $pdo->prepare("SELECT id FROM activity_submissions WHERE activity_id IN ({$ph})");
                $subSt->execute($actIds);
                $subIds = array_map('intval', $subSt->fetchAll(PDO::FETCH_COLUMN));
                if (!empty($subIds)) {
                    $sph = implode(',', array_fill(0, count($subIds), '?'));
                    $execSafe("DELETE FROM activity_attachments WHERE submission_id IN ({$sph})", $subIds);
                }
                $execSafe("DELETE FROM activity_submissions WHERE activity_id IN ({$ph})", $actIds);
                $execSafe("DELETE FROM teacher_activities WHERE id IN ({$ph})", $actIds);
            }
        } catch (Throwable $e) {}
        $execSafe("DELETE FROM announcements WHERE LOWER(TRIM(created_by)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM notifications WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM announcement_recipients WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))", [$username]);
        $execSafe("DELETE FROM login_attempts WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))", [$username]);
    }
    if ($email !== '') {
        $execSafe("DELETE FROM supervisor_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))", [$email]);
        $execSafe("DELETE FROM login_attempts WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))", [$email]);
    }
}

function ensureStudentProfileNameColumns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN first_name VARCHAR(100) NULL AFTER full_name"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN middle_name VARCHAR(100) NULL AFTER first_name"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN last_name VARCHAR(100) NULL AFTER middle_name"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN suffix VARCHAR(20) NULL AFTER last_name"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN age INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN place_of_birth VARCHAR(150) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN civil_status VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN first_name VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN middle_name VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN last_name VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN dob VARCHAR(20) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN age INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN place_of_birth VARCHAR(150) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN gender VARCHAR(30) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_roster_imports ADD COLUMN civil_status VARCHAR(50) NULL"); } catch (Throwable $e) {}
}

function formatFormalTitleCase(?string $value): string
{
    $str = trim((string)$value);
    if ($str === '') {
        return '';
    }
    $str = preg_replace('/\s+/u', ' ', $str) ?? $str;
    $out = '';
    $capitalizeNext = true;
    $len = function_exists('mb_strlen') ? mb_strlen($str, 'UTF-8') : strlen($str);
    for ($i = 0; $i < $len; $i++) {
        $ch = function_exists('mb_substr') ? mb_substr($str, $i, 1, 'UTF-8') : $str[$i];
        if (preg_match('/[\s\-\/\(\)\.,]/u', $ch)) {
            $out .= $ch;
            $capitalizeNext = true;
        } elseif (preg_match('/\p{L}/u', $ch)) {
            if ($capitalizeNext) {
                $out .= function_exists('mb_strtoupper') ? mb_strtoupper($ch, 'UTF-8') : strtoupper($ch);
            } else {
                $out .= function_exists('mb_strtolower') ? mb_strtolower($ch, 'UTF-8') : strtolower($ch);
            }
            $capitalizeNext = false;
        } else {
            $out .= $ch;
            if ($ch === "'" || preg_match('/[0-9]/', $ch)) {
                $capitalizeNext = false;
            } else {
                $capitalizeNext = true;
            }
        }
    }
    return $out;
}

function resolvePersonNameParts(array $input, array $fallback = []): array
{
    $hasExplicitParts = array_key_exists('firstName', $input) || array_key_exists('first_name', $input)
        || array_key_exists('middleName', $input) || array_key_exists('middle_name', $input)
        || array_key_exists('lastName', $input) || array_key_exists('last_name', $input)
        || array_key_exists('suffix', $input);

    $firstName = trim((string)($input['firstName'] ?? ($input['first_name'] ?? ($fallback['first_name'] ?? ($fallback['firstName'] ?? '')))));
    $middleName = trim((string)($input['middleName'] ?? ($input['middle_name'] ?? ($fallback['middle_name'] ?? ($fallback['middleName'] ?? '')))));
    $lastName = trim((string)($input['lastName'] ?? ($input['last_name'] ?? ($fallback['last_name'] ?? ($fallback['lastName'] ?? '')))));
    $suffix = trim((string)($input['suffix'] ?? ($fallback['suffix'] ?? '')));
    if ($suffix === 'None') {
        $suffix = '';
    }
    $fullName = trim((string)($input['fullName'] ?? ($input['full_name'] ?? ($fallback['full_name'] ?? ($fallback['fullName'] ?? '')))));

    if (($hasExplicitParts && ($firstName !== '' || $lastName !== '')) || ($fullName === '' && ($firstName !== '' || $lastName !== ''))) {
        $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName, $suffix], static fn($v) => $v !== '')));
    } elseif ($fullName !== '' && $firstName === '' && $lastName === '') {
        $suffixList = ['jr.', 'jr', 'sr.', 'sr', 'ii', 'iii', 'iv', 'v', 'vi'];
        if (str_contains($fullName, ',')) {
            [$lastPart, $restRaw] = explode(',', $fullName, 2);
            $lastName = trim($lastPart);
            $restParts = array_values(array_filter(preg_split('/\s+/', trim($restRaw)) ?: [], static fn($v) => $v !== ''));
            if (count($restParts) > 1) {
                $lastP = strtolower(rtrim(end($restParts), '.'));
                if (in_array($lastP, $suffixList, true)) {
                    $suffix = array_pop($restParts);
                }
            }
            if (count($restParts) === 1) {
                $firstName = $restParts[0];
            } elseif (count($restParts) >= 2) {
                $middleName = array_pop($restParts);
                $firstName = implode(' ', $restParts);
            }
        } else {
            $parts = array_values(array_filter(preg_split('/\s+/', $fullName) ?: [], static fn($v) => $v !== ''));
            if (count($parts) > 1) {
                $lastP = strtolower(rtrim(end($parts), '.'));
                if (in_array($lastP, $suffixList, true)) {
                    $suffix = array_pop($parts);
                }
            }
            if (count($parts) === 1) {
                $firstName = $parts[0];
            } elseif (count($parts) === 2) {
                $firstName = $parts[0];
                $lastName = $parts[1];
            } elseif (count($parts) === 3) {
                $firstName = $parts[0];
                $middleName = $parts[1];
                $lastName = $parts[2];
            } elseif (count($parts) > 3) {
                $firstName = implode(' ', array_slice($parts, 0, count($parts) - 2));
                $middleName = $parts[count($parts) - 2];
                $lastName = end($parts);
            }
        }
    }

    $firstName = formatFormalTitleCase($firstName);
    $middleName = formatFormalTitleCase($middleName);
    $lastName = formatFormalTitleCase($lastName);
    if (($hasExplicitParts && ($firstName !== '' || $lastName !== '')) || ($firstName !== '' || $lastName !== '')) {
        $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName, $suffix], static fn($v) => $v !== '')));
    } else {
        $fullName = formatFormalTitleCase($fullName);
    }

    return [
        'fullName'   => $fullName,
        'firstName'  => $firstName,
        'middleName' => $middleName,
        'lastName'   => $lastName,
        'suffix'     => $suffix,
    ];
}

/**
 * Sync existing published announcements (admin/school-wide and matching teacher/section/strand)
 * into announcement_recipients and notifications for a student account, including newly created accounts.
 */
function syncAnnouncementsForStudent(PDO $pdo, array $studentContext): int
{
    $userId = (int)($studentContext['userId'] ?? ($studentContext['user_id'] ?? ($studentContext['id'] ?? 0)));
    $username = trim((string)($studentContext['username'] ?? ''));

    if ($username === '' && $userId <= 0) {
        return 0;
    }

    // Resolve user row
    $uStmt = $userId > 0
        ? $pdo->prepare('SELECT id, username, email, full_name, role, section_assignment, track FROM users WHERE id = ? LIMIT 1')
        : $pdo->prepare('SELECT id, username, email, full_name, role, section_assignment, track FROM users WHERE LOWER(TRIM(username)) = LOWER(?) LIMIT 1');
    $uStmt->execute([$userId > 0 ? $userId : $username]);
    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);

    if ($uRow) {
        $userId = (int)$uRow['id'];
        $username = trim((string)$uRow['username']);
        if (strtolower(trim((string)($uRow['role'] ?? ''))) !== 'student') {
            return 0;
        }
    } elseif ($username === '') {
        return 0;
    }

    $stuEmail = trim((string)($studentContext['email'] ?? ($uRow['email'] ?? '')));
    $stuFullName = trim((string)($studentContext['fullName'] ?? ($uRow['full_name'] ?? '')));

    // Resolve student profile row for teacher/section/strand scoping
    $spRow = null;
    if ($userId > 0) {
        $spQ = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $spQ->execute([$userId]);
        $spRow = $spQ->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$spRow && $stuEmail !== '') {
        $spQ = $pdo->prepare('SELECT * FROM student_profiles WHERE LOWER(email) = LOWER(?) ORDER BY id DESC LIMIT 1');
        $spQ->execute([$stuEmail]);
        $spRow = $spQ->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$spRow && $stuFullName !== '') {
        $spQ = $pdo->prepare('SELECT * FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
        $spQ->execute([$stuFullName]);
        $spRow = $spQ->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $stuTeacherId = (int)($studentContext['teacherId'] ?? ($spRow['teacher_id'] ?? 0));
    $stuTeacherUser = strtolower(trim((string)($studentContext['teacherUsername'] ?? ($spRow['teacher_username'] ?? ''))));
    $stuTeacherName = strtolower(trim((string)($studentContext['teacherName'] ?? ($spRow['teacher_name'] ?? ''))));
    $stuSection = strtolower(trim((string)($studentContext['section'] ?? ($spRow['section'] ?? ($uRow['section_assignment'] ?? '')))));
    $stuStrand = strtolower(trim((string)($studentContext['strand'] ?? ($spRow['strand'] ?? ''))));
    $stuTrack = strtolower(trim((string)($studentContext['track'] ?? ($spRow['track'] ?? ($uRow['track'] ?? '')))));

    $annStmt = $pdo->query("SELECT * FROM announcements WHERE LOWER(status) = 'published' ORDER BY id ASC");
    $allAnns = $annStmt ? $annStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    if (empty($allAnns)) {
        return 0;
    }

    $existingStmt = $pdo->prepare('SELECT announcement_id FROM announcement_recipients WHERE LOWER(TRIM(username)) = LOWER(?)');
    $existingStmt->execute([$username]);
    $existingIds = [];
    foreach ($existingStmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $existingIds[(int)$aid] = true;
    }

    $existingNotifStmt = $pdo->prepare("SELECT related_id FROM notifications WHERE LOWER(TRIM(username)) = LOWER(?) AND type = 'announcement' AND related_id IS NOT NULL");
    $existingNotifStmt->execute([$username]);
    $existingNotifIds = [];
    foreach ($existingNotifStmt->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $existingNotifIds[(string)$rid] = true;
    }

    $insRec = $pdo->prepare("
        INSERT IGNORE INTO announcement_recipients (announcement_id, user_id, username, role, is_read)
        VALUES (?, ?, ?, 'student', 0)
    ");

    $authorCache = [];
    $resolveAuthor = static function (PDO $pdo, array $ann) use (&$authorCache): array {
        $aId = (int)($ann['author_id'] ?? 0);
        $aName = trim((string)($ann['author_name'] ?? ($ann['created_by'] ?? '')));
        $cacheKey = $aId > 0 ? "id:{$aId}" : "name:" . strtolower($aName);
        if (isset($authorCache[$cacheKey])) {
            return $authorCache[$cacheKey];
        }
        $row = null;
        if ($aId > 0) {
            $q = $pdo->prepare('SELECT id, username, full_name, section_assignment FROM users WHERE id = ? LIMIT 1');
            $q->execute([$aId]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$row && $aName !== '') {
            $q = $pdo->prepare('SELECT id, username, full_name, section_assignment FROM users WHERE LOWER(TRIM(username)) = LOWER(?) OR LOWER(TRIM(full_name)) = LOWER(?) LIMIT 1');
            $q->execute([$aName, $aName]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $info = [
            'id'       => $row ? (int)$row['id'] : $aId,
            'username' => strtolower(trim((string)($row['username'] ?? ''))),
            'fullName' => strtolower(trim((string)($row['full_name'] ?? $aName))),
            'section'  => strtolower(trim((string)($row['section_assignment'] ?? ''))),
        ];
        $authorCache[$cacheKey] = $info;
        return $info;
    };

    $added = 0;
    foreach ($allAnns as $ann) {
        $annId = (int)($ann['id'] ?? 0);
        if ($annId <= 0 || isset($existingIds[$annId])) {
            continue;
        }

        $authorRole = strtolower(trim((string)($ann['author_role'] ?? 'admin')));
        $isTeacherAuthor = in_array($authorRole, ['teacher', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'adviser', 'monitor', 'coordinator'], true);
        $aud = strtolower(trim((string)($ann['audience'] ?? '')));
        $tType = strtolower(trim((string)($ann['target_type'] ?? 'all')));
        $tVal = strtolower(trim((string)($ann['target_value'] ?? '')));

        $eligible = false;
        if (!$isTeacherAuthor) {
            $eligible = (
                $aud === 'all'
                || $aud === 'everyone'
                || str_contains($aud, 'student')
                || ($tType === 'role' && in_array($tVal, ['student', 'students', 'all', 'everyone'], true))
                || in_array($tVal, ['everyone', 'all', 'students', 'all designated students', 'all portal users'], true)
                || ($aud === '' && in_array($tType, ['all', 'designated', ''], true) && ($tVal === '' || str_contains($tVal, 'student')))
            );
        } else {
            if (in_array($tType, ['specific', 'individual'], true)) {
                $eligible = false;
            } else {
                $authorInfo = $resolveAuthor($pdo, $ann);
                $matchesTeacher = (
                    ($stuTeacherId > 0 && $authorInfo['id'] > 0 && $stuTeacherId === $authorInfo['id'])
                    || ($stuTeacherUser !== '' && $authorInfo['username'] !== '' && $stuTeacherUser === $authorInfo['username'])
                    || ($stuTeacherName !== '' && $authorInfo['fullName'] !== '' && (
                        $stuTeacherName === $authorInfo['fullName']
                        || str_contains($stuTeacherName, $authorInfo['fullName'])
                        || str_contains($authorInfo['fullName'], $stuTeacherName)
                    ))
                    || ($authorInfo['section'] !== '' && $stuSection !== '' && $authorInfo['section'] === $stuSection)
                );
                if ($matchesTeacher) {
                    if ($tType === 'section' && $tVal !== '') {
                        $eligible = ($stuSection !== '' && $stuSection === $tVal);
                    } elseif ($tType === 'strand' && $tVal !== '') {
                        $eligible = (
                            ($stuStrand !== '' && ($stuStrand === $tVal || str_contains($stuStrand, $tVal)))
                            || ($stuTrack !== '' && ($stuTrack === $tVal || str_contains($stuTrack, $tVal)))
                        );
                    } else {
                        $eligible = true;
                    }
                }
            }
        }

        if (!$eligible) {
            continue;
        }

        try {
            $insRec->execute([$annId, $userId > 0 ? $userId : null, $username]);
            if (!isset($existingNotifIds[(string)$annId])) {
                $authorLabel = trim((string)($ann['author_name'] ?? ($ann['created_by'] ?? 'Coordinator')));
                $title = (string)($ann['title'] ?? 'System Announcement');
                $msg = (string)($ann['message'] ?? '');
                createNotification(
                    $pdo,
                    $username,
                    'student',
                    'announcement',
                    "New Announcement: {$title}",
                    "From {$authorLabel}: " . mb_strimwidth($msg, 0, 100, '...'),
                    $annId
                );
                $existingNotifIds[(string)$annId] = true;
            }
            $added++;
        } catch (Throwable $e) {}
    }

    return $added;
}

/**
 * Authorize and stream an uploaded student file inline (used by files.php?action=download and download.php).
 */
function streamAuthorizedStudentFile(): void
{
    applyCorsHeaders('GET, OPTIONS');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }

    $sessionUser = requireAuth(['admin', 'teacher', 'supervisor', 'student']);
    $authRole = strtolower($sessionUser['role'] ?? '');
    $authUsername = trim((string)($sessionUser['username'] ?? ''));
    $authUserId = (int)($sessionUser['id'] ?? 0);

    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid file ID.');
    }

    try {
        $pdo = getConnection();
        $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ?');
        $stmt->execute([$id]);
        $file = $stmt->fetch();

        $resolvedFilePath = $file ? resolveStoredUploadPath((string)($file['file_path'] ?? '')) : null;
        if (!$file || !$resolvedFilePath) {
            http_response_code(404);
            exit('File not found.');
        }

        if ($authRole === 'student') {
            $ownerUsername = trim((string)($file['user_id'] ?? ''));
            $ownerStudentId = (int)($file['student_id'] ?? 0);
            $userStudentId = (int)($sessionUser['studentProfileId'] ?? 0);

            if ($userStudentId <= 0 && ($authUserId > 0 || $authUsername !== '')) {
                $spStmt = $pdo->prepare('SELECT sp.id FROM student_profiles sp LEFT JOIN users u ON u.id = ? WHERE sp.user_id = ? OR (u.email IS NOT NULL AND u.email != "" AND sp.email = u.email) LIMIT 1');
                $spStmt->execute([$authUserId, $authUserId]);
                $userStudentId = (int)($spStmt->fetchColumn() ?: 0);
            }

            $isOwner = ($ownerUsername !== '' && strcasecmp($ownerUsername, $authUsername) === 0) ||
                       ($userStudentId > 0 && $ownerStudentId === $userStudentId) ||
                       ($authUserId > 0 && $ownerStudentId === $authUserId);

            if (!$isOwner) {
                http_response_code(403);
                exit('Access denied: You can only download your own uploaded files.');
            }
        }

        if (in_array($authRole, ['teacher', 'adviser', 'monitor', 'coordinator', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor'], true)) {
            $teacherUsername = trim((string)($file['teacher_username'] ?? ''));
            $teacherId = (int)($file['teacher_id'] ?? 0);
            $matchesDirectly = ($teacherUsername !== '' && strcasecmp($teacherUsername, $authUsername) === 0)
                || ($teacherId > 0 && $teacherId === $authUserId);
            if ($teacherUsername !== '' && !$matchesDirectly) {
                $authSection = trim((string)($sessionUser['section_assignment'] ?? ''));
                $chk = $pdo->prepare('SELECT id FROM student_profiles WHERE (id = ? OR LOWER(TRIM(email)) = LOWER(TRIM(?)) OR LOWER(TRIM(full_name)) = LOWER(TRIM(?))) AND (teacher_id = ? OR LOWER(TRIM(teacher_username)) = LOWER(TRIM(?)) OR LOWER(TRIM(monitor_username)) = LOWER(TRIM(?)) OR (? != "" AND LOWER(TRIM(section)) = LOWER(TRIM(?)))) LIMIT 1');
                $chk->execute([
                    $file['student_id'],
                    (string)($file['user_id'] ?? ''),
                    (string)($file['student_name'] ?? ''),
                    $authUserId,
                    $authUsername,
                    $authUsername,
                    $authSection,
                    $authSection,
                ]);
                if (!$chk->fetch()) {
                    http_response_code(403);
                    exit('Access denied: Student is not assigned to you.');
                }
            }
        }

        $mimeType = trim((string)($file['file_type'] ?? ''));
        if ($mimeType === '' || $mimeType === 'application/octet-stream') {
            $ext = strtolower(pathinfo((string)$file['file_name'], PATHINFO_EXTENSION));
            $extMap = [
                'pdf'  => 'application/pdf',
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png'  => 'image/png',
                'gif'  => 'image/gif',
                'webp' => 'image/webp',
                'doc'  => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls'  => 'application/vnd.ms-excel',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ];
            $mimeType = $extMap[$ext] ?? 'application/octet-stream';
        }

        if (function_exists('header_remove')) {
            @header_remove('X-Frame-Options');
        }
        header("Content-Security-Policy: frame-ancestors 'self' https://tshsimmersion.site https://www.tshsimmersion.site http://localhost http://127.0.0.1");
        header('Content-Type: ' . $mimeType);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="' . basename((string)$file['file_name']) . '"');
        header('Content-Length: ' . filesize($resolvedFilePath));
        readfile($resolvedFilePath);
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Unable to download file.');
    }
}

/**
 * Generate a cryptographically random complex password containing uppercase,
 * lowercase, numeric, and special characters.
 */
function generateComplexPassword(int $length = 12): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '!@#$%*?';
    $all = $upper . $lower . $digits . $symbols;

    $targetLen = max(8, $length);
    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];

    $allLen = strlen($all);
    while (count($chars) < $targetLen) {
        $chars[] = $all[random_int(0, $allLen - 1)];
    }

    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

/**
 * Validate minimum password length (at least 4 characters, no character-type restrictions)
 * for account creation, password resets, and updates.
 * Returns null if valid, or a descriptive error message otherwise.
 */
function validateComplexPassword(string $password): ?string
{
    if (strlen($password) < 4) {
        return 'Password must be at least 4 characters long.';
    }
    return null;
}

/**
 * Resolve all active password hash columns in `users`, migrating legacy `pin_hash`
 * to `password_hash` when possible and ensuring VARCHAR(255) width so bcrypt/argon2
 * hashes are never silently truncated.
 */
function resolveUserPasswordColumns(PDO $pdo, bool $forceRefresh = false): array
{
    static $cachedCols = null;
    if ($cachedCols !== null && !$forceRefresh) {
        return $cachedCols;
    }

    $found = [];
    try {
        $colRows = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC);
        $colTypes = [];
        foreach ($colRows as $colRow) {
            $fieldName = (string) ($colRow['Field'] ?? '');
            if ($fieldName !== '') {
                $colTypes[$fieldName] = strtolower((string) ($colRow['Type'] ?? ''));
            }
        }

        $hasPwHash = array_key_exists('password_hash', $colTypes);
        $hasPinHash = array_key_exists('pin_hash', $colTypes);

        if (!$hasPwHash && $hasPinHash) {
            try {
                $pdo->exec('ALTER TABLE users CHANGE COLUMN pin_hash password_hash VARCHAR(255) NOT NULL');
                $hasPwHash = true;
                $hasPinHash = false;
                $colTypes['password_hash'] = 'varchar(255)';
            } catch (Throwable $e) {}
        }

        if ($hasPwHash) {
            $typeStr = $colTypes['password_hash'] ?? '';
            if (preg_match('/^(?:var)?char\((\d+)\)/i', $typeStr, $m) && (int) $m[1] < 255) {
                try {
                    $pdo->exec('ALTER TABLE users MODIFY COLUMN password_hash VARCHAR(255) NOT NULL');
                } catch (Throwable $e) {}
            }
            $found[] = 'password_hash';
        }
        if ($hasPinHash) {
            $typeStr = $colTypes['pin_hash'] ?? '';
            if (preg_match('/^(?:var)?char\((\d+)\)/i', $typeStr, $m) && (int) $m[1] < 255) {
                try {
                    $pdo->exec('ALTER TABLE users MODIFY COLUMN pin_hash VARCHAR(255) NOT NULL');
                } catch (Throwable $e) {}
            }
            $found[] = 'pin_hash';
        }
    } catch (Throwable $e) {}

    if (empty($found)) {
        $found = ['password_hash'];
    }

    $cachedCols = $found;
    return $cachedCols;
}

/**
 * Resolve the primary password hash column in the `users` table, migrating legacy
 * `pin_hash` to `password_hash` when possible so both fresh and existing DBs work.
 */
function resolveUserPasswordColumn(PDO $pdo): string
{
    $cols = resolveUserPasswordColumns($pdo);
    return $cols[0] ?? 'password_hash';
}

/**
 * Persist a password hash across all existing password hash columns (`password_hash`
 * and legacy `pin_hash` if both exist) so columns can never drift out of sync.
 */
function persistUserPasswordHash(PDO $pdo, int $userId, string $newHash): void
{
    if ($userId <= 0 || $newHash === '') {
        return;
    }
    $pwCols = resolveUserPasswordColumns($pdo);
    $setClauses = [];
    $params = [];
    foreach ($pwCols as $col) {
        if (!in_array($col, ['password_hash', 'pin_hash'], true)) {
            continue;
        }
        $setClauses[] = "{$col} = ?";
        $params[] = $newHash;
    }
    if (empty($setClauses)) {
        $setClauses[] = 'password_hash = ?';
        $params[] = $newHash;
    }
    $params[] = $userId;
    $pdo->prepare('UPDATE users SET ' . implode(', ', $setClauses) . ' WHERE id = ?')->execute($params);
}

/**
 * Verify a candidate password against a `users` row across `password_hash`, `pin_hash`,
 * and any legacy `password` column. Modern bcrypt/argon2 hashes are strictly verified
 * via `password_verify`. Legacy/manually inserted plaintext, MD5, or SHA-256 values are
 * verified in constant time and flagged for immediate automatic rehash upgrade.
 */
function verifyUserPasswordAgainstRow(array $row, string $rawPassword, string $pwCol = 'password_hash'): array
{
    $hashCandidates = array_values(array_unique(array_filter([
        trim((string) ($row[$pwCol] ?? '')),
        trim((string) ($row['password_hash'] ?? '')),
        trim((string) ($row['pin_hash'] ?? '')),
        trim((string) ($row['password'] ?? '')),
    ], static fn($h) => $h !== '')));

    $trimmed = trim($rawPassword);
    $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $trimmed);
    $cleaned = is_string($cleaned) ? $cleaned : $trimmed;
    $variants = array_values(array_unique(array_filter([
        $trimmed,
        $rawPassword,
        $cleaned,
    ], static fn($v) => $v !== '')));

    foreach ($hashCandidates as $cand) {
        $info = password_get_info($cand);
        $isModernHash = !empty($info['algo']);

        if ($isModernHash) {
            foreach ($variants as $variant) {
                if (password_verify($variant, $cand)) {
                    return [
                        'valid'        => true,
                        'matchedHash'  => $cand,
                        'needsRehash'  => password_needs_rehash($cand, PASSWORD_DEFAULT),
                        'matchedPlain' => $variant,
                    ];
                }
            }
            continue;
        }

        // Non-password_hash stored value (e.g. legacy seed or manual phpMyAdmin plaintext/MD5/SHA-256)
        foreach ($variants as $variant) {
            $legacyMatch = hash_equals($cand, $variant);
            if (!$legacyMatch && strlen($cand) === 32 && ctype_xdigit($cand)) {
                $legacyMatch = hash_equals(strtolower($cand), md5($variant));
            }
            if (!$legacyMatch && strlen($cand) === 64 && ctype_xdigit($cand)) {
                $legacyMatch = hash_equals(strtolower($cand), hash('sha256', $variant));
            }
            if ($legacyMatch) {
                return [
                    'valid'        => true,
                    'matchedHash'  => $cand,
                    'needsRehash'  => true,
                    'matchedPlain' => $variant,
                ];
            }
        }
    }

    return [
        'valid'        => false,
        'matchedHash'  => '',
        'needsRehash'  => false,
        'matchedPlain' => '',
    ];
}

/**
 * Determine whether a deployment field (company, supervisor, monitor) holds a real value
 * rather than blank or a UI placeholder such as "Unassigned" or "-- No Teacher Monitor --".
 */
function isMeaningfulAssignmentValue(?string $value): bool
{
    $trimmed = trim((string) ($value ?? ''));
    if ($trimmed === '' || strpos($trimmed, '--') === 0) {
        return false;
    }

    $placeholders = [
        'not assigned',
        'unassigned',
        'none',
        'null',
        'n/a',
        'na',
        '-',
        '—',
    ];
    return !in_array(strtolower($trimmed), $placeholders, true);
}

/**
 * Resolve supervisor or monitor assignment fields (camelCase / snake_case) and hydrate
 * missing username/full_name from the `users` table when an ID is supplied.
 */
function resolveDeploymentParticipant(PDO $pdo, array $input, string $prefix): array
{
    $camelId = $prefix . 'Id';
    $snakeId = $prefix . '_id';
    $camelUser = $prefix . 'Username';
    $snakeUser = $prefix . '_username';
    $camelName = $prefix . 'Name';
    $snakeName = $prefix . '_name';

    $idVal = isset($input[$camelId]) ? (int) $input[$camelId] : (isset($input[$snakeId]) ? (int) $input[$snakeId] : 0);
    $id = $idVal > 0 ? $idVal : null;

    $rawUser = trim((string) ($input[$camelUser] ?? ($input[$snakeUser] ?? '')));
    $username = (strcasecmp($rawUser, 'SELF') !== 0 && isMeaningfulAssignmentValue($rawUser)) ? $rawUser : '';

    $rawName = trim((string) ($input[$camelName] ?? ($input[$snakeName] ?? '')));
    $name = isMeaningfulAssignmentValue($rawName) ? $rawName : '';

    if ($id !== null && ($username === '' || $name === '')) {
        try {
            $stmt = $pdo->prepare('SELECT id, username, full_name FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if ($username === '' && isMeaningfulAssignmentValue($row['username'] ?? '')) {
                    $username = trim((string) $row['username']);
                }
                if ($name === '' && isMeaningfulAssignmentValue($row['full_name'] ?? '')) {
                    $name = trim((string) $row['full_name']);
                }
            }
        } catch (Throwable $e) {}
    }

    $assigned = ($id !== null || $username !== '' || $name !== '');
    return [
        'id'       => $id,
        'username' => $username !== '' ? $username : null,
        'name'     => $name !== '' ? $name : null,
        'assigned' => $assigned,
    ];
}

/**
 * Find all active monitoring-capable teacher/monitor accounts explicitly assigned
 * to the given host partner company in `users.company_assignment`.
 */
function findActiveCompanyMonitors(PDO $pdo, string $companyName): array
{
    $targetKey = normalizeCompanyCompareKey($companyName);
    if ($targetKey === '') {
        return [];
    }

    $stmt = $pdo->query("
        SELECT id, username, full_name, role, sub_role, company_assignment, status
        FROM users
        WHERE (
            LOWER(TRIM(COALESCE(role, ''))) IN ('teacher', 'adviser', 'monitor', 'teacher_monitor', 'teacher monitor', 'teacher_adviser', 'teacher adviser')
            OR LOWER(TRIM(COALESCE(sub_role, ''))) = 'monitor'
        )
          AND LOWER(TRIM(COALESCE(status, 'active'))) = 'active'
        ORDER BY id ASC
    ");
    if (!$stmt) {
        return [];
    }

    $matches = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $assignedList = parseCompanyAssignmentList($row['company_assignment'] ?? '');
        foreach ($assignedList as $comp) {
            if (normalizeCompanyCompareKey($comp) === $targetKey) {
                $uname = trim((string) ($row['username'] ?? ''));
                $fname = trim((string) ($row['full_name'] ?? '')) ?: $uname;
                $matches[] = [
                    'id'       => (int) $row['id'],
                    'username' => $uname !== '' ? $uname : null,
                    'name'     => $fname !== '' ? $fname : null,
                    'assigned' => true,
                ];
                break;
            }
        }
    }
    return $matches;
}

/**
 * Check whether any monitor input field carries the legacy 'SELF' (Adviser / Self) sentinel.
 */
function hasSelfSentinelMonitorInput(array $input): bool
{
    foreach (['monitorId', 'monitor_id', 'monitorUsername', 'monitor_username', 'monitorName', 'monitor_name', 'teacherMonitor'] as $key) {
        if (isset($input[$key]) && strcasecmp(trim((string) $input[$key]), 'SELF') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Resolve and validate the monitoring teacher for a student deployment to `$companyName`:
 * - Rejects legacy 'SELF' (Adviser / Self) sentinel values.
 * - Rejects deployment if no active monitoring teacher is assigned to `$companyName`.
 * - Rejects if the caller explicitly specified a teacher/adviser NOT assigned to `$companyName`.
 * - Auto-assigns the company's assigned monitoring teacher when omitted.
 */
function resolveCompanyDeploymentMonitor(PDO $pdo, string $companyName, array $requestedMonitor = [], array $rawInput = []): array
{
    if (!empty($rawInput) && hasSelfSentinelMonitorInput($rawInput)) {
        jsonError("Students cannot be auto-assigned to Adviser / Self. Assign a monitoring teacher to '{$companyName}' first.", 400);
    }
    $companyMonitors = findActiveCompanyMonitors($pdo, $companyName);
    if (empty($companyMonitors)) {
        jsonError("Cannot deploy to '{$companyName}': No active Teacher Monitor is assigned to this company. Assign a monitoring teacher to '{$companyName}' under User Accounts first.", 400);
    }

    $hasRequested = !empty($requestedMonitor['assigned'])
        || !empty($requestedMonitor['id'])
        || trim((string) ($requestedMonitor['username'] ?? '')) !== ''
        || trim((string) ($requestedMonitor['name'] ?? '')) !== '';

    if (!$hasRequested) {
        return $companyMonitors[0];
    }

    $reqId = isset($requestedMonitor['id']) ? (int) $requestedMonitor['id'] : 0;
    $reqUser = strtolower(trim((string) ($requestedMonitor['username'] ?? '')));
    $reqName = strtolower(trim((string) ($requestedMonitor['name'] ?? '')));

    foreach ($companyMonitors as $cm) {
        $cmUser = strtolower(trim((string) ($cm['username'] ?? '')));
        $cmName = strtolower(trim((string) ($cm['name'] ?? '')));
        if (
            ($reqId > 0 && $reqId === (int) $cm['id'])
            || ($reqUser !== '' && $cmUser !== '' && $reqUser === $cmUser)
            || ($reqName !== '' && $cmName !== '' && $reqName === $cmName)
        ) {
            return $cm;
        }
    }

    jsonError("Invalid Teacher Monitor for '{$companyName}': Students can only be assigned to a monitoring teacher assigned to that company.", 400);
}

/**
 * Verify that if a student account is already deployed to a partner company, it also
 * has an assigned workplace supervisor and teacher monitor before permitting login.
 * Undeployed students are allowed to log in so they can submit pre-immersion documents first.
 * Returns null if eligible, or an error message explaining why login is blocked.
 */
function evaluateStudentLoginDeploymentEligibility(PDO $pdo, array|false|null $spRow, array|false|null $userRow = null): ?string
{
    if (!is_array($spRow) || !$spRow) {
        return null;
    }

    $placementStatus = strtolower(trim((string) ($spRow['placement_status'] ?? '')));
    $hasCompany = isMeaningfulAssignmentValue($spRow['company_assignment'] ?? '') && $placementStatus !== 'unassigned';

    $hasSupervisor = (!empty($spRow['supervisor_id']) && (int) $spRow['supervisor_id'] > 0)
        || isMeaningfulAssignmentValue($spRow['supervisor_username'] ?? '')
        || isMeaningfulAssignmentValue($spRow['supervisor_name'] ?? '');

    $hasMonitor = (!empty($spRow['monitor_id']) && (int) $spRow['monitor_id'] > 0)
        || isMeaningfulAssignmentValue($spRow['monitor_username'] ?? '')
        || isMeaningfulAssignmentValue($spRow['monitor_name'] ?? '');

    if ((!$hasCompany || !$hasSupervisor || !$hasMonitor) && !empty($spRow['id'])) {
        try {
            $saStmt = $pdo->prepare(
                'SELECT partner_name, supervisor_id, supervisor_username, supervisor_name, monitor_id, monitor_username, status
                 FROM student_assignments
                 WHERE student_id = ? AND status IN ("assigned", "active")
                 ORDER BY id DESC LIMIT 1'
            );
            $saStmt->execute([(int) $spRow['id']]);
            $saRow = $saStmt->fetch(PDO::FETCH_ASSOC);
            if ($saRow) {
                if (!$hasCompany && isMeaningfulAssignmentValue($saRow['partner_name'] ?? '')) {
                    $hasCompany = true;
                }
                if (!$hasSupervisor && (
                    (!empty($saRow['supervisor_id']) && (int) $saRow['supervisor_id'] > 0)
                    || isMeaningfulAssignmentValue($saRow['supervisor_username'] ?? '')
                    || isMeaningfulAssignmentValue($saRow['supervisor_name'] ?? '')
                )) {
                    $hasSupervisor = true;
                }
                if (!$hasMonitor && (
                    (!empty($saRow['monitor_id']) && (int) $saRow['monitor_id'] > 0)
                    || isMeaningfulAssignmentValue($saRow['monitor_username'] ?? '')
                )) {
                    $hasMonitor = true;
                }
            }
        } catch (Throwable $e) {}
    }

    // Allow undeployed students to log in so they can submit clearance documents first
    if (!$hasCompany) {
        return null;
    }
    if (!$hasSupervisor && !$hasMonitor) {
        return 'Access denied: You cannot log in because your deployment is missing an assigned workplace supervisor and teacher monitor. Please contact your teacher adviser.';
    }
    if (!$hasSupervisor) {
        return 'Access denied: You cannot log in because no workplace supervisor is assigned to your deployment yet. Please contact your teacher adviser.';
    }
    if (!$hasMonitor) {
        return 'Access denied: You cannot log in because no teacher monitor is assigned to your deployment yet. Please contact your teacher adviser.';
    }

    return null;
}

/**
 * When a student is deployed/assigned to a supervisor, notify that supervisor
 * if the student has already submitted their Student Information Sheet.
 */
function notifySupervisorInfoSheetOnDeploy(
    PDO $pdo,
    int $spId,
    string $studentName,
    string $company = '',
    ?int $supervisorId = null,
    ?string $supervisorUsername = null
): void {
    // Supervisors must not receive notifications when students submit documents (Info Sheets remain viewable on demand).
    return;
}

function normalizeCompanyCompareKey(?string $value): string
{
    $decoded = html_entity_decode(trim((string) ($value ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $collapsed = preg_replace('/\s+/u', ' ', trim($decoded)) ?? trim($decoded);
    $alnum = preg_replace('/[^a-z0-9]/', '', strtolower($collapsed));
    return ($alnum !== null && $alnum !== '') ? $alnum : strtolower($collapsed);
}

/**
 * Parse a single company name, JSON array, or delimited list stored in `company_assignment`
 * into a clean deduplicated array of company names (ignoring placeholders like "Unassigned").
 */
function parseCompanyAssignmentList($raw): array
{
    $candidates = [];
    if (is_array($raw)) {
        $candidates = $raw;
    } else {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return [];
        }
        if ($str[0] === '[') {
            $decoded = json_decode($str, true);
            if (is_array($decoded)) {
                $candidates = $decoded;
            }
        }
        if (empty($candidates)) {
            if (str_contains($str, '||')) {
                $candidates = explode('||', $str);
            } elseif (str_contains($str, ';')) {
                $candidates = explode(';', $str);
            } else {
                $candidates = [$str];
            }
        }
    }

    $result = [];
    $seen = [];
    foreach ($candidates as $item) {
        $name = trim((string) $item);
        if ($name === '' || !isMeaningfulAssignmentValue($name)) {
            continue;
        }
        $key = normalizeCompanyCompareKey($name);
        if ($key !== '' && !isset($seen[$key])) {
            $seen[$key] = true;
            $result[] = $name;
        }
    }
    return $result;
}

/**
 * Normalize & serialize one or multiple company assignments for storage in `users.company_assignment`:
 * - empty -> null
 * - 1 company -> plain string
 * - 2+ companies -> JSON array string
 */
function serializeCompanyAssignments($raw, bool $applyTitleCase = true): ?string
{
    $items = parseCompanyAssignmentList($raw);
    if (empty($items)) {
        return null;
    }
    if ($applyTitleCase) {
        $items = array_map(fn($c) => formatFormalTitleCase($c), $items);
        $items = parseCompanyAssignmentList($items);
    }
    if (empty($items)) {
        return null;
    }
    if (count($items) === 1) {
        return $items[0];
    }
    return json_encode(array_values($items), JSON_UNESCAPED_UNICODE);
}

function computeAutomaticPartnerMoaStatus(?string $expirationDate): string
{
    $exp = trim((string) ($expirationDate ?? ''));
    if ($exp !== '') {
        $expTs = strtotime(substr($exp, 0, 10));
        $todayTs = strtotime(date('Y-m-d'));
        if ($expTs !== false && $todayTs !== false && $expTs < $todayTs) {
            return 'expired';
        }
    }
    return 'active';
}

/**
 * Promote a partner's MOA status from pending/empty to active once a supervisor
 * (or admin) acknowledges an MOA submission for that partner.
 */
function activatePartnerOnMoaAcknowledged(PDO $pdo, int $partnerId = 0, string $companyName = ''): bool
{
    $cleanName = trim($companyName);
    if ($partnerId <= 0 && $cleanName === '') {
        return false;
    }
    try {
        $stmt = $pdo->prepare("
            UPDATE partners
               SET moa_status = CASE
                       WHEN expiration_date IS NOT NULL AND expiration_date < CURRENT_DATE THEN 'expired'
                       ELSE 'active'
                   END,
                   date_signed = COALESCE(date_signed, CURRENT_DATE)
             WHERE (
                   (? > 0 AND id = ?)
                   OR (? != '' AND LOWER(TRIM(company_name)) = LOWER(TRIM(?)))
               )
               AND LOWER(TRIM(COALESCE(moa_status, 'pending'))) != 'active'
        ");
        $stmt->execute([$partnerId, $partnerId, $cleanName, $cleanName]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Automatically keep partners.moa_status synchronized with expiration_date:
 * - expired when expiration_date < CURRENT_DATE
 * - active when not expired (heals any legacy 'pending' / stale rows)
 */
function reconcileAcknowledgedPartnerMoas(PDO $pdo): int
{
    $updated = 0;
    try {
        $expStmt = $pdo->query("
            UPDATE partners
               SET moa_status = 'expired'
             WHERE expiration_date IS NOT NULL
               AND expiration_date < CURRENT_DATE
               AND LOWER(TRIM(COALESCE(moa_status, ''))) != 'expired'
        ");
        if ($expStmt) {
            $updated += $expStmt->rowCount();
        }
        $actStmt = $pdo->query("
            UPDATE partners
               SET moa_status = 'active',
                   date_signed = COALESCE(date_signed, CURRENT_DATE)
             WHERE (expiration_date IS NULL OR expiration_date >= CURRENT_DATE)
               AND LOWER(TRIM(COALESCE(moa_status, 'pending'))) != 'active'
        ");
        if ($actStmt) {
            $updated += $actStmt->rowCount();
        }
    } catch (Throwable $e) {
        return $updated;
    }
    return $updated;
}

function normalizeRequirementDocName(string $name): string
{
    $clean = strtolower(trim($name));
    $clean = str_replace(["'", "’", "`"], '', $clean);
    $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
    if ($clean === 'parents consent') {
        return 'parent consent';
    }
    return $clean;
}

/**
 * Compute authoritative immersion completion status for one or more student_profiles rows.
 * Used both by api/students.php GET enrichment and backend POST evaluation gates.
 */
function attachEvaluationEligibilityToStudentRows(PDO $pdo, array $rows): array
{
    if (empty($rows)) {
        return [];
    }

    $requiredDocsMap = [
        'application letter'   => 'Application Letter',
        'resume'               => 'Resume',
        'barangay clearance'   => 'Barangay Clearance',
        'police clearance'     => 'Police Clearance',
        'mayors clearance'     => "Mayor's Clearance",
        'medical certificate'  => 'Medical Certificate',
        'parent consent'       => 'Parent Consent',
        'industry assignment'  => 'Industry Assignment',
    ];

    $spIds = [];
    $userIds = [];
    $lowerKeys = [];
    $rowKeys = [];

    foreach ($rows as $idx => $row) {
        $spId = (int)($row['id'] ?? 0);
        $userId = (int)($row['user_id'] ?? 0);
        $portalUser = strtolower(trim((string)($row['portal_username'] ?? ($row['username'] ?? ''))));
        $email = strtolower(trim((string)($row['email'] ?? '')));
        $lrn = strtolower(trim((string)($row['lrn'] ?? '')));
        $fullName = strtolower(trim((string)($row['full_name'] ?? ($row['student_name'] ?? ''))));

        if ($spId > 0) $spIds[$spId] = $spId;
        if ($userId > 0) $userIds[$userId] = $userId;

        $keys = [];
        if ($spId > 0) $keys[(string)$spId] = true;
        if ($userId > 0) $keys[(string)$userId] = true;
        if ($portalUser !== '') $keys[$portalUser] = true;
        if ($lrn !== '') $keys[$lrn] = true;
        if ($email !== '') {
            $keys[$email] = true;
            $atPos = strpos($email, '@');
            if ($atPos !== false && $atPos > 0) {
                $keys[substr($email, 0, $atPos)] = true;
            }
        }
        if ($fullName !== '') $keys[$fullName] = true;

        foreach (array_keys($keys) as $k) {
            $lowerKeys[$k] = $k;
        }
        $rowKeys[$idx] = array_keys($keys);
    }

    $allIds = array_values(array_unique(array_merge(array_values($spIds), array_values($userIds))));
    $allStrings = array_values($lowerKeys);

    // 1. Approved pre-immersion documents
    $approvedDocsRows = [];
    if (!empty($allStrings)) {
        try {
            $ph = implode(',', array_fill(0, count($allStrings), '?'));
            $stmt = $pdo->prepare("
                SELECT LOWER(TRIM(COALESCE(user_id, ''))) AS uid_key,
                       LOWER(TRIM(COALESCE(student_name, ''))) AS sname_key,
                       document_name, file_name
                FROM files
                WHERE LOWER(TRIM(COALESCE(status, ''))) = 'approved'
                  AND (LOWER(TRIM(COALESCE(user_id, ''))) IN ({$ph}) OR LOWER(TRIM(COALESCE(student_name, ''))) IN ({$ph}))
            ");
            $stmt->execute(array_merge($allStrings, $allStrings));
            $approvedDocsRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $approvedDocsRows = [];
        }
    }

    // 2. Non-absent DTR records (deduplicated per row id per student)
    $dtrRows = [];
    if (!empty($allIds) || !empty($allStrings)) {
        try {
            $conds = [];
            $params = [];
            if (!empty($allIds)) {
                $phId = implode(',', array_fill(0, count($allIds), '?'));
                $conds[] = "student_id IN ({$phId})";
                $params = array_merge($params, $allIds);
            }
            if (!empty($allStrings)) {
                $phStr = implode(',', array_fill(0, count($allStrings), '?'));
                $conds[] = "LOWER(TRIM(COALESCE(username, ''))) IN ({$phStr})";
                $conds[] = "LOWER(TRIM(COALESCE(student_name, ''))) IN ({$phStr})";
                $conds[] = "LOWER(TRIM(COALESCE(lrn, ''))) IN ({$phStr})";
                $params = array_merge($params, $allStrings, $allStrings, $allStrings);
            }
            $stmt = $pdo->prepare("
                SELECT id, student_id, status, shift_date, time_in, time_out, total_duration,
                       LOWER(TRIM(COALESCE(username, ''))) AS u_key,
                       LOWER(TRIM(COALESCE(student_name, ''))) AS sn_key,
                       LOWER(TRIM(COALESCE(lrn, ''))) AS lrn_key,
                       COALESCE(hours_rendered, 0) AS hours_rendered
                FROM dtr_records
                WHERE LOWER(TRIM(COALESCE(status, ''))) != 'absent'
                  AND (" . implode(' OR ', $conds) . ")
            ");
            $stmt->execute($params);
            $dtrRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $dtrRows = [];
        }
    }

    // 3. Accomplishment journals (excluding draft / returned)
    $journalRows = [];
    if (!empty($allStrings)) {
        try {
            $phStr = implode(',', array_fill(0, count($allStrings), '?'));
            $stmt = $pdo->prepare("
                SELECT id,
                       LOWER(TRIM(COALESCE(username, ''))) AS u_key,
                       LOWER(TRIM(COALESCE(student_name, ''))) AS sn_key
                FROM accomplishment_journals
                WHERE LOWER(TRIM(COALESCE(status, ''))) NOT IN ('returned', 'draft')
                  AND (LOWER(TRIM(COALESCE(username, ''))) IN ({$phStr}) OR LOWER(TRIM(COALESCE(student_name, ''))) IN ({$phStr}))
            ");
            $stmt->execute(array_merge($allStrings, $allStrings));
            $journalRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $journalRows = [];
        }
    }

    // 4. Portfolio reflection essays
    $reflectionRows = [];
    if (!empty($allIds) || !empty($allStrings)) {
        try {
            $conds = [];
            $params = [];
            if (!empty($allIds)) {
                $phId = implode(',', array_fill(0, count($allIds), '?'));
                $conds[] = "student_id IN ({$phId})";
                $params = array_merge($params, $allIds);
            }
            if (!empty($allStrings)) {
                $phStr = implode(',', array_fill(0, count($allStrings), '?'));
                $conds[] = "LOWER(TRIM(COALESCE(username, ''))) IN ({$phStr})";
                $params = array_merge($params, $allStrings);
            }
            $stmt = $pdo->prepare("
                SELECT student_id, LOWER(TRIM(COALESCE(username, ''))) AS u_key
                FROM portfolio_reflections
                WHERE TRIM(COALESCE(reflection_text, '')) != ''
                  AND (" . implode(' OR ', $conds) . ")
            ");
            $stmt->execute($params);
            $reflectionRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $reflectionRows = [];
        }
    }

    // 5. Required clearance Teacher Activities + completed submissions
    $requiredTeacherActs = [];
    $actSubRows = [];
    try {
        $taStmt = $pdo->query("
            SELECT id, teacher_id, LOWER(TRIM(COALESCE(teacher_username, ''))) AS tu,
                   LOWER(TRIM(COALESCE(target_type, 'all'))) AS target_type,
                   COALESCE(target_value, '') AS target_value
            FROM teacher_activities
            WHERE status = 'active' AND required_for_clearance = 1
        ");
        $requiredTeacherActs = $taStmt ? $taStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (!empty($requiredTeacherActs)) {
            $actIds = array_map(fn($a) => (int)$a['id'], $requiredTeacherActs);
            $phAct = implode(',', array_fill(0, count($actIds), '?'));
            $subStmt = $pdo->prepare("
                SELECT activity_id, student_id, LOWER(TRIM(COALESCE(student_username, ''))) AS su
                FROM activity_submissions
                WHERE activity_id IN ({$phAct})
                  AND LOWER(TRIM(COALESCE(status, ''))) IN ('submitted', 'reviewed', 'approved')
            ");
            $subStmt->execute($actIds);
            $actSubRows = $subStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $requiredTeacherActs = [];
        $actSubRows = [];
    }

    foreach ($rows as $idx => &$row) {
        $spId = (int)($row['id'] ?? 0);
        $userId = (int)($row['user_id'] ?? 0);
        $keysLookup = array_flip($rowKeys[$idx]);

        // Deployment check
        $company = trim((string)($row['company_assignment'] ?? ($row['company'] ?? '')));
        $isDeployed = ($company !== '' && !in_array(strtolower($company), ['not assigned', 'unassigned', 'none', 'n/a', 'pending'], true));

        // Approved docs check
        $approvedDocSet = [];
        foreach ($approvedDocsRows as $dr) {
            $uKey = $dr['uid_key'] ?? '';
            $snKey = $dr['sname_key'] ?? '';
            if (($uKey !== '' && isset($keysLookup[$uKey])) || ($snKey !== '' && isset($keysLookup[$snKey]))) {
                $norm = normalizeRequirementDocName((string)($dr['document_name'] ?? ($dr['file_name'] ?? '')));
                if (isset($requiredDocsMap[$norm])) {
                    $approvedDocSet[$norm] = true;
                }
            }
        }
        $approvedDocsCount = count($approvedDocSet);
        $requiredDocsTotal = count($requiredDocsMap);

        // Immersion hours check
        $seenDtrIds = [];
        $dtrHoursSum = 0.0;
        foreach ($dtrRows as $dtr) {
            $did = (int)($dtr['id'] ?? 0);
            if ($did > 0 && isset($seenDtrIds[$did])) {
                continue;
            }
            if (isWeekendAutoAbsentDtrRow($dtr)) {
                continue;
            }
            $dStId = (int)($dtr['student_id'] ?? 0);
            $dUser = $dtr['u_key'] ?? '';
            $dName = $dtr['sn_key'] ?? '';
            $dLrn = $dtr['lrn_key'] ?? '';
            $matches = (($spId > 0 && $dStId === $spId)
                || ($userId > 0 && $dStId === $userId)
                || ($dUser !== '' && isset($keysLookup[$dUser]))
                || ($dName !== '' && isset($keysLookup[$dName]))
                || ($dLrn !== '' && isset($keysLookup[$dLrn])));
            if ($matches) {
                if ($did > 0) $seenDtrIds[$did] = true;
                $dtrHoursSum += computeEffectiveDtrHours($dtr);
            }
        }
        if ($dtrHoursSum <= 0 && !empty($row['hours_rendered'])) {
            $dtrHoursSum = (float)$row['hours_rendered'];
        }
        $dtrHoursSum = round($dtrHoursSum, 2);
        $row['hours_rendered'] = $dtrHoursSum;
        $row['hoursRendered'] = $dtrHoursSum;

        // Daily journals check
        $seenJournalIds = [];
        foreach ($journalRows as $jr) {
            $jid = (int)($jr['id'] ?? 0);
            $jUser = $jr['u_key'] ?? '';
            $jName = $jr['sn_key'] ?? '';
            if (($jUser !== '' && isset($keysLookup[$jUser])) || ($jName !== '' && isset($keysLookup[$jName]))) {
                $seenJournalIds[$jid > 0 ? $jid : count($seenJournalIds) + 1] = true;
            }
        }
        $journalsCount = count($seenJournalIds);

        // Portfolio reflection check
        $hasReflection = false;
        foreach ($reflectionRows as $rr) {
            $rStId = (int)($rr['student_id'] ?? 0);
            $rUser = $rr['u_key'] ?? '';
            if (($spId > 0 && $rStId === $spId)
                || ($userId > 0 && $rStId === $userId)
                || ($rUser !== '' && isset($keysLookup[$rUser]))) {
                $hasReflection = true;
                break;
            }
        }

        // Required Teacher Activities check
        $studentTeacherId = (int)($row['teacher_id'] ?? 0);
        $studentTeacherUser = strtolower(trim((string)($row['teacher_username'] ?? '')));
        $studentTrack = strtolower(trim((string)($row['track'] ?? '')));
        $studentStrand = strtolower(trim((string)($row['strand'] ?? '')));
        $studentSection = strtolower(trim((string)($row['section'] ?? '')));

        $applicableActIds = [];
        foreach ($requiredTeacherActs as $ta) {
            $taTid = (int)($ta['teacher_id'] ?? 0);
            $taTuser = $ta['tu'] ?? '';
            if ($studentTeacherId > 0 || $studentTeacherUser !== '') {
                $teacherMatches = (($studentTeacherId > 0 && $taTid === $studentTeacherId)
                    || ($studentTeacherUser !== '' && $taTuser === $studentTeacherUser));
                if (!$teacherMatches) {
                    continue;
                }
            }

            $tType = $ta['target_type'] ?: 'all';
            $tValRaw = trim((string)($ta['target_value'] ?? ''));
            $tValLower = strtolower($tValRaw);
            $targetsStudent = false;

            if ($tType === 'all' || $tType === '') {
                $targetsStudent = true;
            } elseif ($tType === 'strand') {
                $targetsStudent = ($tValLower !== '' && ($tValLower === $studentTrack || $tValLower === $studentStrand));
            } elseif ($tType === 'section') {
                $targetsStudent = ($tValLower !== '' && $tValLower === $studentSection);
            } elseif ($tType === 'selected_students') {
                $tokens = array_filter(array_map(fn($x) => strtolower(trim($x)), explode(',', $tValRaw)));
                foreach ($tokens as $tok) {
                    if (isset($keysLookup[$tok])) {
                        $targetsStudent = true;
                        break;
                    }
                }
            }
            if ($targetsStudent) {
                $applicableActIds[(int)$ta['id']] = true;
            }
        }

        $reqActTotal = count($applicableActIds);
        $completedActSet = [];
        if ($reqActTotal > 0) {
            foreach ($actSubRows as $sub) {
                $aid = (int)($sub['activity_id'] ?? 0);
                if (!isset($applicableActIds[$aid])) {
                    continue;
                }
                $sStId = (int)($sub['student_id'] ?? 0);
                $sUser = $sub['su'] ?? '';
                if (($spId > 0 && $sStId === $spId)
                    || ($userId > 0 && $sStId === $userId)
                    || ($sUser !== '' && isset($keysLookup[$sUser]))) {
                    $completedActSet[$aid] = true;
                }
            }
        }
        $reqActDone = count($completedActSet);

        $missing = [];
        if (!$isDeployed) {
            $missing[] = 'Host Company deployment pending';
        }
        if ($approvedDocsCount < $requiredDocsTotal) {
            $missing[] = "Pre-Immersion Documents ({$approvedDocsCount}/{$requiredDocsTotal} approved)";
        }
        if ($dtrHoursSum < 80.0) {
            $hrsFormatted = rtrim(rtrim(number_format($dtrHoursSum, 1, '.', ''), '0'), '.');
            $missing[] = "Immersion Hours ({$hrsFormatted}/80 hrs)";
        }
        if ($journalsCount < 10) {
            $missing[] = "Daily Learning Journals ({$journalsCount}/10 completed)";
        }
        if (!$hasReflection) {
            $missing[] = 'Portfolio Reflection Essay not submitted';
        }
        if ($reqActTotal > 0 && $reqActDone < $reqActTotal) {
            $missing[] = "Required Teacher Activities ({$reqActDone}/{$reqActTotal} completed)";
        }

        $eligible = empty($missing);
        $row['evaluation_eligible'] = $eligible ? 1 : 0;
        $row['evaluationEligible'] = $eligible;
        $row['evaluationMissing'] = $missing;
        $row['evaluationChecklist'] = [
            'isDeployed'                  => $isDeployed,
            'approvedDocs'                => $approvedDocsCount,
            'requiredDocsTotal'           => $requiredDocsTotal,
            'hoursRendered'               => $dtrHoursSum,
            'hoursRequired'               => 80,
            'journalsCount'               => $journalsCount,
            'journalsRequired'            => 10,
            'hasReflection'               => $hasReflection,
            'requiredActivitiesTotal'     => $reqActTotal,
            'requiredActivitiesCompleted' => $reqActDone,
        ];
    }
    unset($row);

    return $rows;
}

/**
 * Detect ghost weekend auto-absent DTR rows created without any clock-in.
 */
function isWeekendAutoAbsentDtrRow(array $row): bool
{
    $st = strtolower(trim((string)($row['status'] ?? '')));
    if ($st === 'absent' && empty($row['time_in']) && !empty($row['shift_date'])) {
        $ts = strtotime((string)$row['shift_date']);
        if ($ts !== false && (int)date('N', $ts) >= 6) {
            return true;
        }
    }
    return false;
}

/**
 * Compute effective rendered hours for a single DTR record using stored hours_rendered,
 * total_duration text, or time_in / time_out (deducting 1h lunch across 12:00-13:00, capped at 8h).
 */
function computeEffectiveDtrHours(array $row): float
{
    $statusLower = strtolower(trim((string)($row['status'] ?? '')));
    if ($statusLower === 'absent') {
        return 0.0;
    }

    $hrs = (float)($row['hours_rendered'] ?? 0);
    if ($hrs > 0) {
        return round($hrs, 2);
    }

    $durationText = trim((string)($row['total_duration'] ?? ''));
    if ($durationText !== '' && preg_match('/(\d+)\s*h(?:\s*(\d+)\s*m)?/i', $durationText, $m)) {
        $hPart = (int)$m[1];
        $mPart = isset($m[2]) ? (int)$m[2] : 0;
        $parsed = round($hPart + ($mPart / 60), 2);
        if ($parsed > 0) {
            return min(8.0, $parsed);
        }
    }

    $timeIn = trim((string)($row['time_in'] ?? ''));
    $timeOut = trim((string)($row['time_out'] ?? ''));
    $shiftDate = trim((string)($row['shift_date'] ?? '1970-01-01'));
    if ($shiftDate === '') {
        $shiftDate = '1970-01-01';
    }
    if ($timeIn !== '' && $timeOut !== '') {
        $stTs = strtotime("{$shiftDate} {$timeIn}");
        $etTs = strtotime("{$shiftDate} {$timeOut}");
        if ($stTs !== false && $etTs !== false && $etTs > $stTs) {
            $sec = $etTs - $stTs;
            $lStart = strtotime("{$shiftDate} 12:00:00");
            $lEnd = strtotime("{$shiftDate} 13:00:00");
            if ($lStart !== false && $lEnd !== false && $stTs < $lStart && $etTs >= $lEnd) {
                $sec = max(0, $sec - 3600);
            }
            return min(8.0, round($sec / 3600, 2));
        }
    }

    return 0.0;
}

/**
 * Batch-resolve real total DTR hours rendered for an array of student rows.
 * Returns a map of input array index => rounded float hours.
 */
function getStudentRenderedHoursMap(PDO $pdo, array $studentRefs): array
{
    if (empty($studentRefs)) {
        return [];
    }

    $ids = [];
    $strings = [];
    $rowKeys = [];

    foreach ($studentRefs as $idx => $row) {
        $spId = (int)($row['student_id'] ?? ($row['id'] ?? 0));
        $userId = (int)($row['user_id'] ?? 0);
        $portalUser = strtolower(trim((string)($row['portal_username'] ?? ($row['username'] ?? ''))));
        $email = strtolower(trim((string)($row['email'] ?? ($row['profileEmail'] ?? ''))));
        $lrn = strtolower(trim((string)($row['lrn'] ?? '')));
        $fullName = strtolower(trim((string)($row['full_name'] ?? ($row['student_name'] ?? ($row['name'] ?? '')))));

        if ($spId > 0) $ids[$spId] = $spId;
        if ($userId > 0) $ids[$userId] = $userId;

        $keys = [];
        if ($spId > 0) $keys[(string)$spId] = true;
        if ($userId > 0) $keys[(string)$userId] = true;
        if ($portalUser !== '') $keys[$portalUser] = true;
        if ($lrn !== '') $keys[$lrn] = true;
        if ($email !== '') {
            $keys[$email] = true;
            $atPos = strpos($email, '@');
            if ($atPos !== false && $atPos > 0) {
                $keys[substr($email, 0, $atPos)] = true;
            }
        }
        if ($fullName !== '') $keys[$fullName] = true;

        foreach (array_keys($keys) as $k) {
            $strings[$k] = $k;
        }
        $rowKeys[$idx] = [
            'spId'   => $spId,
            'userId' => $userId,
            'lookup' => $keys,
        ];
    }

    $allIds = array_values($ids);
    $allStrings = array_values($strings);
    $dtrRows = [];

    if (!empty($allIds) || !empty($allStrings)) {
        try {
            $conds = [];
            $params = [];
            if (!empty($allIds)) {
                $phId = implode(',', array_fill(0, count($allIds), '?'));
                $conds[] = "student_id IN ({$phId})";
                $params = array_merge($params, $allIds);
            }
            if (!empty($allStrings)) {
                $phStr = implode(',', array_fill(0, count($allStrings), '?'));
                $conds[] = "LOWER(TRIM(COALESCE(username, ''))) IN ({$phStr})";
                $conds[] = "LOWER(TRIM(COALESCE(student_name, ''))) IN ({$phStr})";
                $conds[] = "LOWER(TRIM(COALESCE(lrn, ''))) IN ({$phStr})";
                $params = array_merge($params, $allStrings, $allStrings, $allStrings);
            }
            $stmt = $pdo->prepare("
                SELECT id, student_id, status, shift_date, time_in, time_out, total_duration, hours_rendered,
                       LOWER(TRIM(COALESCE(username, ''))) AS u_key,
                       LOWER(TRIM(COALESCE(student_name, ''))) AS sn_key,
                       LOWER(TRIM(COALESCE(lrn, ''))) AS lrn_key
                FROM dtr_records
                WHERE LOWER(TRIM(COALESCE(status, ''))) != 'absent'
                  AND (" . implode(' OR ', $conds) . ")
            ");
            $stmt->execute($params);
            $dtrRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $dtrRows = [];
        }
    }

    $result = [];
    foreach ($studentRefs as $idx => $row) {
        $rk = $rowKeys[$idx];
        $spId = $rk['spId'];
        $userId = $rk['userId'];
        $lookup = $rk['lookup'];
        $seenDtrIds = [];
        $sum = 0.0;

        foreach ($dtrRows as $dtr) {
            $did = (int)($dtr['id'] ?? 0);
            if ($did > 0 && isset($seenDtrIds[$did])) continue;
            if (isWeekendAutoAbsentDtrRow($dtr)) continue;
            $dStId = (int)($dtr['student_id'] ?? 0);
            $dUser = $dtr['u_key'] ?? '';
            $dName = $dtr['sn_key'] ?? '';
            $dLrn = $dtr['lrn_key'] ?? '';
            $matched = (($spId > 0 && $dStId === $spId)
                || ($userId > 0 && $dStId === $userId)
                || ($dUser !== '' && isset($lookup[$dUser]))
                || ($dName !== '' && isset($lookup[$dName]))
                || ($dLrn !== '' && isset($lookup[$dLrn])));
            if ($matched) {
                if ($did > 0) $seenDtrIds[$did] = true;
                $sum += computeEffectiveDtrHours($dtr);
            }
        }

        if ($sum <= 0 && !empty($row['hours_rendered'])) {
            $sum = (float)$row['hours_rendered'];
        }
        $result[$idx] = round($sum, 2);
    }

    return $result;
}

/**
 * Resolve total rendered hours for a single student reference.
 */
function getSingleStudentRenderedHours(PDO $pdo, array $studentRef): float
{
    $map = getStudentRenderedHoursMap($pdo, [$studentRef]);
    return (float)($map[0] ?? 0.0);
}

/**
 * Sync student_profiles.hours_rendered column if available.
 */
function syncStudentProfileHoursRendered(PDO $pdo, int $studentId, string $username = '', string $studentName = '', string $lrn = ''): void
{
    try {
        $stmt = $pdo->prepare("
            SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.email, u.username AS portal_username, sp.hours_rendered
            FROM student_profiles sp
            LEFT JOIN users u ON u.id = sp.user_id
            WHERE (? > 0 AND (sp.id = ? OR sp.user_id = ?))
               OR (? != '' AND (LOWER(TRIM(COALESCE(u.username, ''))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(sp.email, ''))) = LOWER(TRIM(?))))
               OR (? != '' AND LOWER(TRIM(COALESCE(sp.full_name, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND sp.lrn = ?)
            LIMIT 1
        ");
        $stmt->execute([$studentId, $studentId, $studentId, $username, $username, $username, $studentName, $studentName, $lrn, $lrn]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $total = getSingleStudentRenderedHours($pdo, $row);
            $pdo->prepare('UPDATE student_profiles SET hours_rendered = ? WHERE id = ?')->execute([$total, (int)$row['id']]);
        }
    } catch (Throwable $e) {}
}

/**
 * Evaluate whether a single student has completed all immersion requirements before
 * supervisor or teacher evaluation can be submitted.
 */
function evaluateStudentEvaluationEligibility(PDO $pdo, array $studentRef): array
{
    $studentId = (int)($studentRef['student_id'] ?? ($studentRef['studentId'] ?? ($studentRef['id'] ?? 0)));
    $username = trim((string)($studentRef['username'] ?? ($studentRef['student_username'] ?? '')));
    $studentName = trim((string)($studentRef['student_name'] ?? ($studentRef['studentName'] ?? ($studentRef['full_name'] ?? ''))));

    $spRow = null;
    try {
        $stmt = $pdo->prepare("
            SELECT sp.*, u.username AS portal_username
            FROM student_profiles sp
            LEFT JOIN users u ON u.id = sp.user_id
            WHERE (? > 0 AND (sp.id = ? OR sp.user_id = ?))
               OR (? != '' AND (LOWER(TRIM(COALESCE(u.username, ''))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(sp.email, ''))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(sp.full_name, ''))) = LOWER(TRIM(?))))
               OR (? != '' AND LOWER(TRIM(COALESCE(sp.full_name, ''))) = LOWER(TRIM(?)))
            ORDER BY (? > 0 AND sp.id = ?) DESC
            LIMIT 1
        ");
        $stmt->execute([
            $studentId, $studentId, $studentId,
            $username, $username, $username, $username,
            $studentName, $studentName,
            $studentId, $studentId,
        ]);
        $spRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $spRow = null;
    }

    if (!$spRow) {
        $spRow = [
            'id'                 => $studentId,
            'user_id'            => 0,
            'full_name'          => $studentName,
            'portal_username'    => $username,
            'email'              => '',
            'company_assignment' => '',
            'hours_rendered'     => 0,
            'track'              => '',
            'strand'             => '',
            'section'            => '',
            'teacher_id'         => 0,
            'teacher_username'   => '',
        ];
    }

    $enriched = attachEvaluationEligibilityToStudentRows($pdo, [$spRow]);
    $first = $enriched[0] ?? [];
    return [
        'eligible'  => !empty($first['evaluationEligible']),
        'missing'   => $first['evaluationMissing'] ?? ['Student completion records not verified'],
        'checklist' => $first['evaluationChecklist'] ?? [],
        'student'   => $first,
    ];
}

/**
 * Resolve normalized role, sub_role, and monitor/company context for a teacher or monitor actor.
 */
function resolveTeacherMonitorContext(PDO $pdo, int $teacherId = 0, string $teacherUsername = '', array $fallbackUser = []): array
{
    $userRow = null;
    $cleanUser = trim($teacherUsername);
    try {
        if ($teacherId > 0) {
            $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, section_assignment, track FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$teacherId]);
            $userRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$userRow && $cleanUser !== '') {
            $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, section_assignment, track FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) OR LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1');
            $stmt->execute([$cleanUser, $cleanUser]);
            $userRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $e) {
        $userRow = null;
    }

    $id = (int) ($userRow['id'] ?? ($teacherId > 0 ? $teacherId : ($fallbackUser['id'] ?? 0)));
    $username = trim((string) ($userRow['username'] ?? ($cleanUser !== '' ? $cleanUser : ($fallbackUser['username'] ?? ''))));
    $fullName = trim((string) ($userRow['full_name'] ?? ($fallbackUser['fullName'] ?? ($fallbackUser['full_name'] ?? ''))));
    $role = strtolower(trim((string) ($userRow['role'] ?? ($fallbackUser['role'] ?? ''))));
    $subRole = strtolower(trim((string) ($userRow['sub_role'] ?? ($fallbackUser['subRole'] ?? ($fallbackUser['sub_role'] ?? '')))));
    $rawCompany = (string) ($userRow['company_assignment'] ?? ($fallbackUser['companyAssignment'] ?? ($fallbackUser['company_assignment'] ?? '')));
    $companies = parseCompanyAssignmentList($rawCompany);
    $companyKeys = [];
    foreach ($companies as $c) {
        $k = normalizeCompanyCompareKey($c);
        if ($k !== '') {
            $companyKeys[] = $k;
        }
    }

    $isMonitor = in_array($role, ['monitor', 'teacher_monitor', 'teacher monitor'], true)
        || in_array($subRole, ['monitor', 'teacher_monitor', 'teacher monitor'], true);

    return [
        'id'          => $id,
        'username'    => $username,
        'fullName'    => $fullName,
        'role'        => $role,
        'subRole'     => $subRole,
        'isMonitor'   => $isMonitor,
        'section'     => trim((string) ($userRow['section_assignment'] ?? ($fallbackUser['sectionAssignment'] ?? ($fallbackUser['section_assignment'] ?? '')))),
        'track'       => trim((string) ($userRow['track'] ?? ($fallbackUser['track'] ?? ''))),
        'companies'   => $companies,
        'companyKeys' => array_values(array_unique($companyKeys)),
    ];
}

/**
 * Expand normalized company keys into exact DB company_assignment / partner names so
 * whitespace or punctuation differences still match reliably in SQL IN (...) clauses.
 */
function expandCompanyNamesByKeys(PDO $pdo, array $companyKeys, array $seedNames = []): array
{
    $keySet = [];
    foreach ($companyKeys as $k) {
        if ($k !== '') {
            $keySet[$k] = true;
        }
    }
    if (empty($keySet)) {
        return [];
    }

    $variants = [];
    $addIfMatch = static function (string $raw) use (&$variants, $keySet): void {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return;
        }
        $k = normalizeCompanyCompareKey($trimmed);
        if ($k !== '' && isset($keySet[$k])) {
            $variants[strtolower($trimmed)] = strtolower($trimmed);
        }
    };

    foreach ($seedNames as $seed) {
        $addIfMatch((string) $seed);
    }

    try {
        foreach ($pdo->query("SELECT DISTINCT company_name FROM partners WHERE company_name IS NOT NULL AND TRIM(company_name) != ''")->fetchAll(PDO::FETCH_COLUMN) as $cn) {
            $addIfMatch((string) $cn);
        }
    } catch (Throwable $e) {}

    try {
        foreach ($pdo->query("SELECT DISTINCT company_assignment FROM student_profiles WHERE company_assignment IS NOT NULL AND TRIM(company_assignment) != ''")->fetchAll(PDO::FETCH_COLUMN) as $ca) {
            $addIfMatch((string) $ca);
        }
    } catch (Throwable $e) {}

    return array_values($variants);
}

/**
 * Collect lowercase DB company names actively monitored by users other than `$ctx`,
 * so adviser-only views exclude students placed at a partner company owned by a monitor.
 */
function findOtherMonitorsCompanyNames(PDO $pdo, array $ctx): array
{
    $selfId = (int) ($ctx['id'] ?? 0);
    $selfUser = strtolower(trim((string) ($ctx['username'] ?? '')));
    $selfKeys = array_flip(is_array($ctx['companyKeys'] ?? null) ? $ctx['companyKeys'] : []);
    $otherKeys = [];

    try {
        $stmt = $pdo->query("
            SELECT id, username, company_assignment
            FROM users
            WHERE (
                LOWER(TRIM(COALESCE(role, ''))) IN ('teacher', 'adviser', 'monitor', 'teacher_monitor', 'teacher monitor', 'teacher_adviser', 'teacher adviser')
                OR LOWER(TRIM(COALESCE(sub_role, ''))) = 'monitor'
            )
              AND LOWER(TRIM(COALESCE(status, 'active'))) = 'active'
              AND company_assignment IS NOT NULL
              AND TRIM(company_assignment) != ''
        ");
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $rowId = (int) ($row['id'] ?? 0);
            $rowUser = strtolower(trim((string) ($row['username'] ?? '')));
            if (($selfId > 0 && $rowId === $selfId) || ($selfUser !== '' && $rowUser === $selfUser)) {
                continue;
            }
            foreach (parseCompanyAssignmentList((string) ($row['company_assignment'] ?? '')) as $comp) {
                $k = normalizeCompanyCompareKey($comp);
                if ($k !== '' && !isset($selfKeys[$k])) {
                    $otherKeys[$k] = $k;
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }

    if (empty($otherKeys)) {
        return [];
    }

    return expandCompanyNamesByKeys($pdo, array_values($otherKeys));
}

/**
 * Hydrate effective monitor metadata (`monitor_id`, `monitor_username`, `monitor_name`)
 * on fetched student rows using linked `student_assignments` or active company monitors.
 */
function hydrateStudentEffectiveMonitors(PDO $pdo, array $rows): array
{
    if (empty($rows)) {
        return $rows;
    }

    $monitorsByKey = [];
    $monitorsById = [];
    $monitorsByUsername = [];
    try {
        $mStmt = $pdo->query("
            SELECT id, username, full_name, role, sub_role, company_assignment
            FROM users
            WHERE (
                LOWER(TRIM(COALESCE(role, ''))) IN ('teacher', 'adviser', 'monitor', 'teacher_monitor', 'teacher monitor', 'teacher_adviser', 'teacher adviser')
                OR LOWER(TRIM(COALESCE(sub_role, ''))) = 'monitor'
            )
              AND LOWER(TRIM(COALESCE(status, 'active'))) = 'active'
            ORDER BY id ASC
        ");
        foreach ($mStmt ? $mStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $mRow) {
            $mId = (int) ($mRow['id'] ?? 0);
            $mUser = trim((string) ($mRow['username'] ?? ''));
            $mName = trim((string) ($mRow['full_name'] ?? '')) ?: $mUser;
            $monInfo = ['id' => $mId ?: null, 'username' => $mUser, 'name' => $mName];
            if ($mId > 0) {
                $monitorsById[$mId] = $monInfo;
            }
            if ($mUser !== '') {
                $monitorsByUsername[strtolower($mUser)] = $monInfo;
            }
            foreach (parseCompanyAssignmentList((string) ($mRow['company_assignment'] ?? '')) as $comp) {
                $k = normalizeCompanyCompareKey($comp);
                if ($k !== '' && !isset($monitorsByKey[$k])) {
                    $monitorsByKey[$k] = $monInfo;
                }
            }
        }
    } catch (Throwable $e) {}

    $saByStudentId = [];
    $missingIds = [];
    foreach ($rows as $r) {
        $spId = (int) ($r['id'] ?? 0);
        $hasDirectMon = ((int) ($r['monitor_id'] ?? 0) > 0)
            || trim((string) ($r['monitor_username'] ?? '')) !== ''
            || trim((string) ($r['monitor_name'] ?? '')) !== '';
        if ($spId > 0 && !$hasDirectMon) {
            $missingIds[$spId] = $spId;
        }
    }
    if (!empty($missingIds)) {
        try {
            $ph = implode(',', array_fill(0, count($missingIds), '?'));
            $saStmt = $pdo->prepare("
                SELECT sa.student_id, sa.monitor_id, sa.monitor_username, u.full_name AS monitor_full_name
                FROM student_assignments sa
                LEFT JOIN users u ON u.id = sa.monitor_id
                WHERE sa.student_id IN ({$ph})
                  AND COALESCE(sa.status, 'assigned') != 'withdrawn'
                ORDER BY sa.id DESC
            ");
            $saStmt->execute(array_values($missingIds));
            foreach ($saStmt->fetchAll(PDO::FETCH_ASSOC) as $saRow) {
                $sid = (int) ($saRow['student_id'] ?? 0);
                if ($sid > 0 && !isset($saByStudentId[$sid])) {
                    $saByStudentId[$sid] = $saRow;
                }
            }
        } catch (Throwable $e) {}
    }

    foreach ($rows as &$r) {
        $mId = (int) ($r['monitor_id'] ?? 0);
        $mUser = trim((string) ($r['monitor_username'] ?? ''));
        $mName = trim((string) ($r['monitor_name'] ?? ''));

        if ($mId <= 0 && $mUser === '' && $mName === '') {
            $spId = (int) ($r['id'] ?? 0);
            $saRow = $spId > 0 ? ($saByStudentId[$spId] ?? null) : null;
            if ($saRow && (!empty($saRow['monitor_id']) || trim((string) ($saRow['monitor_username'] ?? '')) !== '')) {
                $mId = (int) ($saRow['monitor_id'] ?? 0);
                $mUser = trim((string) ($saRow['monitor_username'] ?? ''));
                $mName = trim((string) ($saRow['monitor_full_name'] ?? ''));
            } else {
                $rawComp = trim((string) ($r['company_assignment'] ?? ($r['company_name'] ?? '')));
                if (isMeaningfulAssignmentValue($rawComp)) {
                    $compKey = normalizeCompanyCompareKey($rawComp);
                    if ($compKey !== '' && isset($monitorsByKey[$compKey])) {
                        $mId = (int) ($monitorsByKey[$compKey]['id'] ?? 0);
                        $mUser = (string) ($monitorsByKey[$compKey]['username'] ?? '');
                        $mName = (string) ($monitorsByKey[$compKey]['name'] ?? '');
                    }
                }
            }
        }

        if ($mId > 0 && isset($monitorsById[$mId])) {
            if ($mUser === '') $mUser = (string) $monitorsById[$mId]['username'];
            if ($mName === '') $mName = (string) $monitorsById[$mId]['name'];
        } elseif ($mUser !== '' && isset($monitorsByUsername[strtolower($mUser)])) {
            $matchedMon = $monitorsByUsername[strtolower($mUser)];
            if ($mId <= 0 && !empty($matchedMon['id'])) $mId = (int) $matchedMon['id'];
            if ($mName === '') $mName = (string) $matchedMon['name'];
        }

        $r['monitor_id'] = $mId > 0 ? $mId : null;
        $r['monitor_username'] = $mUser !== '' ? $mUser : null;
        $r['monitor_name'] = $mName !== '' ? $mName : null;
    }
    unset($r);

    return $rows;
}

/**
 * Build a strict SQL predicate scoping `student_profiles` rows to students actively
 * monitored by `$ctx` (never matching creator `teacher_id` or advisory `section`).
 */
function buildStudentMonitorScopeSql(string $spAlias, array $ctx, ?PDO $pdo = null): array
{
    $id = (int) ($ctx['id'] ?? 0);
    $uname = trim((string) ($ctx['username'] ?? ''));
    $fname = trim((string) ($ctx['fullName'] ?? ''));
    $companies = is_array($ctx['companies'] ?? null) ? $ctx['companies'] : [];
    if ($pdo && !empty($ctx['companyKeys'])) {
        $expanded = expandCompanyNamesByKeys($pdo, $ctx['companyKeys'], $companies);
        if (!empty($expanded)) {
            $companies = $expanded;
        }
    }

    $clauses = [];
    $params = [];

    if ($id > 0) {
        $clauses[] = "{$spAlias}.monitor_id = ?";
        $params[] = $id;
    }
    if ($uname !== '') {
        $clauses[] = "({$spAlias}.monitor_username IS NOT NULL AND TRIM({$spAlias}.monitor_username) != '' AND LOWER(TRIM({$spAlias}.monitor_username)) = LOWER(TRIM(?)))";
        $params[] = $uname;
    }
    if ($fname !== '') {
        $clauses[] = "({$spAlias}.monitor_name IS NOT NULL AND TRIM({$spAlias}.monitor_name) != '' AND LOWER(TRIM({$spAlias}.monitor_name)) = LOWER(TRIM(?)))";
        $params[] = $fname;
    }

    if ($id > 0 || $uname !== '') {
        $saParts = [];
        if ($id > 0) {
            $saParts[] = 'sa.monitor_id = ?';
            $params[] = $id;
        }
        if ($uname !== '') {
            $saParts[] = "(sa.monitor_username IS NOT NULL AND TRIM(sa.monitor_username) != '' AND LOWER(TRIM(sa.monitor_username)) = LOWER(TRIM(?)))";
            $params[] = $uname;
        }
        $saOr = implode(' OR ', $saParts);
        $clauses[] = "(
            ({$spAlias}.monitor_id IS NULL OR {$spAlias}.monitor_id = 0)
            AND TRIM(COALESCE({$spAlias}.monitor_username, '')) = ''
            AND TRIM(COALESCE({$spAlias}.monitor_name, '')) = ''
            AND {$spAlias}.id IN (SELECT sa.student_id FROM student_assignments sa WHERE ({$saOr}) AND COALESCE(sa.status, 'assigned') != 'withdrawn')
        )";
    }

    if (!empty($companies)) {
        $compPh = implode(', ', array_fill(0, count($companies), '?'));
        $clauses[] = "(
            ({$spAlias}.monitor_id IS NULL OR {$spAlias}.monitor_id = 0)
            AND TRIM(COALESCE({$spAlias}.monitor_username, '')) = ''
            AND TRIM(COALESCE({$spAlias}.monitor_name, '')) = ''
            AND LOWER(TRIM(COALESCE({$spAlias}.company_assignment, ''))) IN ({$compPh})
        )";
        foreach ($companies as $c) {
            $params[] = strtolower(trim($c));
        }
    }

    if (empty($clauses)) {
        return ['0 = 1', []];
    }

    return ['(' . implode(' OR ', $clauses) . ')', $params];
}

/**
 * Exclude advisory students already assigned to a different monitoring teacher when an
 * adviser views Monitoring-scoped data.
 */
function buildMonitoringTabAdviserFilterSql(string $spAlias, array $ctx, ?PDO $pdo = null): array
{
    $id = (int) ($ctx['id'] ?? 0);
    $uname = trim((string) ($ctx['username'] ?? ''));
    $fname = trim((string) ($ctx['fullName'] ?? ''));

    $otherCompanySql = '';
    $otherCompanyParams = [];
    if ($pdo) {
        $otherCompanies = findOtherMonitorsCompanyNames($pdo, $ctx);
        if (!empty($otherCompanies)) {
            $ph = implode(', ', array_fill(0, count($otherCompanies), '?'));
            $otherCompanySql = " AND LOWER(TRIM(COALESCE({$spAlias}.company_assignment, ''))) NOT IN ({$ph})";
            $otherCompanyParams = $otherCompanies;
        }
    }

    $selfChecks = [
        "(({$spAlias}.monitor_id IS NULL OR {$spAlias}.monitor_id = 0) AND TRIM(COALESCE({$spAlias}.monitor_username, '')) = '' AND TRIM(COALESCE({$spAlias}.monitor_name, '')) = ''{$otherCompanySql})"
    ];
    $params = $otherCompanyParams;
    if ($id > 0) {
        $selfChecks[] = "{$spAlias}.monitor_id = ?";
        $params[] = $id;
    }
    if ($uname !== '') {
        $selfChecks[] = "LOWER(TRIM(COALESCE({$spAlias}.monitor_username, ''))) = LOWER(TRIM(?))";
        $params[] = $uname;
    }
    if ($fname !== '') {
        $selfChecks[] = "(TRIM(COALESCE({$spAlias}.monitor_username, '')) = '' AND ({$spAlias}.monitor_id IS NULL OR {$spAlias}.monitor_id = 0) AND LOWER(TRIM(COALESCE({$spAlias}.monitor_name, ''))) = LOWER(TRIM(?)))";
        $params[] = $fname;
    }
    return ['(' . implode(' OR ', $selfChecks) . ')', $params];
}

/**
 * Synchronize `student_profiles` and active `student_assignments` monitor fields for all
 * deployed students at the specified partner company names.
 */
function syncCompanyMonitorStudents(PDO $pdo, array $companyNames): void
{
    $wantedKeys = [];
    foreach ($companyNames as $rawComp) {
        $k = normalizeCompanyCompareKey((string) $rawComp);
        if ($k !== '' && !isset($wantedKeys[$k])) {
            $wantedKeys[$k] = trim((string) $rawComp);
        }
    }
    if (empty($wantedKeys)) {
        return;
    }

    try {
        $spStmt = $pdo->query("SELECT id, company_assignment FROM student_profiles WHERE status = 'active' AND company_assignment IS NOT NULL AND TRIM(company_assignment) != ''");
        $spRows = $spStmt ? $spStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        $spRows = [];
    }

    $monitorsByKey = [];
    foreach ($wantedKeys as $k => $compName) {
        $monitors = findActiveCompanyMonitors($pdo, $compName);
        $monitorsByKey[$k] = $monitors[0] ?? ['id' => null, 'username' => null, 'name' => null];
    }

    $updSp = $pdo->prepare('UPDATE student_profiles SET monitor_id = ?, monitor_username = ?, monitor_name = ? WHERE id = ?');
    $updSa = $pdo->prepare("UPDATE student_assignments SET monitor_id = ?, monitor_username = ? WHERE student_id = ? AND COALESCE(status, 'assigned') IN ('assigned', 'active')");

    foreach ($spRows as $sp) {
        $spKey = normalizeCompanyCompareKey((string) ($sp['company_assignment'] ?? ''));
        if ($spKey === '' || !isset($monitorsByKey[$spKey])) {
            continue;
        }
        $mon = $monitorsByKey[$spKey];
        $monId = !empty($mon['id']) ? (int) $mon['id'] : null;
        $monUser = !empty($mon['username']) ? (string) $mon['username'] : null;
        $monName = !empty($mon['name']) ? (string) $mon['name'] : null;
        $spId = (int) $sp['id'];
        try { $updSp->execute([$monId, $monUser, $monName, $spId]); } catch (Throwable $e) {}
        try { $updSa->execute([$monId, $monUser, $spId]); } catch (Throwable $e) {}
    }
}




