<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders('GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

startSessionIfNeeded();

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        jsonError('Method not allowed.', 405);
    }

    $input = getJsonInput();
    $rawUsername = trim((string)($input['username'] ?? ($input['accountIdentifier'] ?? ($input['account_identifier'] ?? ''))));
    $rawPassword = (string)($input['password'] ?? '');
    $password = trim($rawPassword);

    if (checkLoginRateLimit($rawUsername)) {
        jsonError('Too many login attempts. Please wait 5 minutes before trying again.', 429);
    }

    if ($rawUsername === '' || $password === '') {
        jsonError('Username/Email and password are required.');
    }

    $pdo = getConnection();
    $pwCol = resolveUserPasswordColumn($pdo);

    $stmt = $pdo->prepare('
        SELECT * FROM users 
        WHERE (LOWER(TRIM(username)) = LOWER(TRIM(?)) OR LOWER(TRIM(email)) = LOWER(TRIM(?))) 
          AND status = "active"
        ORDER BY (LOWER(TRIM(username)) = LOWER(TRIM(?))) DESC, id DESC
        LIMIT 1
    ');
    $stmt->execute([$rawUsername, $rawUsername, $rawUsername]);
    $row = $stmt->fetch();

    if (!$row) {
        $stStmt = $pdo->prepare('
            SELECT sp.id, sp.user_id, sp.full_name, sp.email, sp.lrn
            FROM student_profiles sp
            WHERE (sp.lrn != "" AND TRIM(sp.lrn) = TRIM(?))
               OR (sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(?)))
            ORDER BY sp.id DESC
            LIMIT 1
        ');
        $stStmt->execute([$rawUsername, $rawUsername]);
        $stRow = $stStmt->fetch();
        if ($stRow) {
            if (!empty($stRow['user_id']) && (int)$stRow['user_id'] > 0) {
                $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND role = "student" AND status = "active" LIMIT 1');
                $uStmt->execute([(int)$stRow['user_id']]);
                $row = $uStmt->fetch();
            }
            if (!$row && !empty($stRow['email'])) {
                $uStmt = $pdo->prepare('SELECT * FROM users WHERE role = "student" AND LOWER(TRIM(email)) = LOWER(TRIM(?)) AND status = "active" LIMIT 1');
                $uStmt->execute([$stRow['email']]);
                $row = $uStmt->fetch();
            }
        }
    }

    if (!$row) {
        $inactStmt = $pdo->prepare('SELECT id, status FROM users WHERE (LOWER(TRIM(username)) = LOWER(TRIM(?)) OR LOWER(TRIM(email)) = LOWER(TRIM(?))) LIMIT 1');
        $inactStmt->execute([$rawUsername, $rawUsername]);
        $inactRow = $inactStmt->fetch();
        if (!$inactRow) {
            $inactSt = $pdo->prepare('
                SELECT u.id, u.status
                FROM student_profiles sp
                INNER JOIN users u ON (u.id = sp.user_id OR (sp.email != "" AND LOWER(TRIM(u.email)) = LOWER(TRIM(sp.email))))
                WHERE (sp.lrn != "" AND TRIM(sp.lrn) = TRIM(?))
                   OR (sp.email != "" AND LOWER(TRIM(sp.email)) = LOWER(TRIM(?)))
                LIMIT 1
            ');
            $inactSt->execute([$rawUsername, $rawUsername]);
            $inactRow = $inactSt->fetch();
        }
        if ($inactRow) {
            $inactStatus = ucfirst($inactRow['status'] ?? 'Disabled');
            logAudit($pdo, $rawUsername, (int)$inactRow['id'], 'Login Blocked - Deactivated', 'auth', null, 'failed', "Account is {$inactStatus}");
            jsonError("This account is currently {$inactStatus}. Access is disabled. Please contact your school administrator.", 403);
        }

        recordFailedLoginAttempt($rawUsername);
        logAudit($pdo, $rawUsername, null, 'Login Attempt', 'auth', null, 'failed', 'User not found');
        jsonError('Invalid login credentials.');
    }

    $username = $row['username'];

    $hashCandidates = array_values(array_unique(array_filter([
        trim((string)($row[$pwCol] ?? '')),
        trim((string)($row['password_hash'] ?? '')),
        trim((string)($row['pin_hash'] ?? '')),
    ], fn($h) => $h !== '')));

    $isPasswordValid = false;
    $matchedHash = '';
    foreach ($hashCandidates as $cand) {
        if (password_verify($password, $cand) || ($rawPassword !== $password && password_verify($rawPassword, $cand))) {
            $isPasswordValid = true;
            $matchedHash = $cand;
            break;
        }
    }

    if ($isPasswordValid && $pwCol === 'password_hash' && empty($row['password_hash']) && $matchedHash !== '') {
        try {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$matchedHash, (int)$row['id']]);
        } catch (Throwable $e) {}
    }

    if (!$isPasswordValid) {
        recordFailedLoginAttempt($rawUsername);
        if ($username !== $rawUsername) {
            recordFailedLoginAttempt($username);
        }
        logAudit($pdo, $username, (int) $row['id'], 'Login Attempt', 'auth', null, 'failed', 'Invalid password');
        jsonError('Invalid login credentials.');
    }

    clearLoginAttempts($rawUsername);
    if ($username !== $rawUsername) {
        clearLoginAttempts($username);
    }

    $sessionData = mapUserRow($row);

    if (strtolower($row['role']) === 'student') {
        $spRow = null;
        try {
            $userId = (int)$row['id'];
            if ($userId > 0) {
                $spStmt = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
                $spStmt->execute([$userId]);
                $spRow = $spStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$spRow && !empty($row['email'])) {
                $spStmt = $pdo->prepare('SELECT * FROM student_profiles WHERE (user_id IS NULL OR user_id = 0) AND LOWER(email) = LOWER(?) ORDER BY id DESC LIMIT 1');
                $spStmt->execute([$row['email']]);
                $spRow = $spStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($spRow && $userId > 0) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$userId, $spRow['id']]);
                    $spRow['user_id'] = $userId;
                }
            }
            if (!$spRow && !empty($row['full_name'])) {
                $spStmt = $pdo->prepare('SELECT * FROM student_profiles WHERE (user_id IS NULL OR user_id = 0) AND LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
                $spStmt->execute([$row['full_name']]);
                $spRow = $spStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($spRow && $userId > 0) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$userId, $spRow['id']]);
                    $spRow['user_id'] = $userId;
                }
            }
            if ($spRow) {
                $sessionData['studentProfileId']  = (int)$spRow['id'];
                $sessionData['lrn']               = $spRow['lrn'] ?? null;
                $sessionData['track']             = $spRow['track'] ?? null;
                $sessionData['section']           = $spRow['section'] ?? null;
                $sessionData['schoolYear']        = $spRow['school_year'] ?? null;
                $assignedComp = trim($spRow['company_assignment'] ?? ($sessionData['companyAssignment'] ?? ''));
                $hasComp = ($assignedComp !== '' && !in_array(strtolower($assignedComp), ['not assigned', 'unassigned', 'none', 'null'], true));
                $sessionData['companyAssignment'] = $hasComp ? $assignedComp : null;
                $sessionData['company']           = $hasComp ? $assignedComp : null;
                $sessionData['placement_status']  = $hasComp ? 'assigned' : 'unassigned';
                $sessionData['placementStatus']   = $hasComp ? 'assigned' : 'unassigned';
                $sessionData['contactNumber']     = $spRow['contact_number'] ?? ($sessionData['contactNumber'] ?? null);
                $sessionData['contact']           = $spRow['contact_number'] ?? ($sessionData['contact'] ?? null);
                $sessionData['dob']               = $spRow['dob'] ?? null;
                $sessionData['gender']            = $spRow['gender'] ?? null;
                $sessionData['address']           = $spRow['address'] ?? null;
                $sessionData['guardian']          = $spRow['guardian'] ?? null;
                $sessionData['guardianContact']   = $spRow['guardian_contact'] ?? null;
                $sessionData['teacherId']         = $spRow['teacher_id'] ?? null;
                $sessionData['teacherUsername']   = $spRow['teacher_username'] ?? null;
                $sessionData['teacherName']       = $spRow['teacher_name'] ?? null;
                $sessionData['coordinator']       = $spRow['teacher_name'] ?? null;
                $sessionData['teacherAdviser']    = $spRow['teacher_name'] ?? null;
                $sessionData['supervisorId']      = !empty($spRow['supervisor_id']) ? (int)$spRow['supervisor_id'] : null;
                $sessionData['supervisorUsername'] = $spRow['supervisor_username'] ?? null;
                $sessionData['supervisorName']    = $spRow['supervisor_name'] ?? null;
                $sessionData['monitorId']         = !empty($spRow['monitor_id']) ? (int)$spRow['monitor_id'] : null;
                $sessionData['monitorUsername']   = $spRow['monitor_username'] ?? null;
                $sessionData['monitorName']       = $spRow['monitor_name'] ?? null;
                $sessionData['photo']             = !empty($spRow['photo']) ? $spRow['photo'] : (!empty($row['photo']) ? $row['photo'] : (!empty($spRow['face_photo']) ? $spRow['face_photo'] : null));
                $sessionData['face_photo']        = !empty($spRow['face_photo']) ? $spRow['face_photo'] : null;
                $sessionData['facePhoto']         = !empty($spRow['face_photo']) ? $spRow['face_photo'] : null;

                if (empty($spRow['user_id'])) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$userId, $spRow['id']]);
                }
            }
        } catch (Throwable $e) {
            
        }

        $deploymentBlockReason = evaluateStudentLoginDeploymentEligibility($pdo, is_array($spRow) ? $spRow : null, is_array($row) ? $row : null);
        if ($deploymentBlockReason !== null) {
            logAudit($pdo, $username, (int) $row['id'], 'Login Blocked - Incomplete Deployment', 'auth', null, 'blocked', $deploymentBlockReason);
            jsonError($deploymentBlockReason, 403);
        }
    }

    $_SESSION['user'] = $sessionData;

    logAudit($pdo, $username, (int) $row['id'], 'Login', 'auth', null, 'success');

    jsonSuccess($sessionData);

} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    jsonError('Database error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
