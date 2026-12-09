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
    if (empty($input) && !empty($_POST) && is_array($_POST)) {
        $input = $_POST;
    }

    $rawUsernameInput = (string)($input['username'] ?? ($input['email'] ?? ($input['accountIdentifier'] ?? ($input['account_identifier'] ?? ''))));
    $rawUsernameClean = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $rawUsernameInput);
    $rawUsername = trim(is_string($rawUsernameClean) ? $rawUsernameClean : $rawUsernameInput);
    $rawPassword = (string)($input['password'] ?? '');
    $password = trim($rawPassword);

    if (checkLoginRateLimit($rawUsername)) {
        jsonError('Too many login attempts. Please wait 5 minutes before trying again.', 429);
    }

    if ($rawUsername === '' || $password === '') {
        jsonError('Username/Email and password are required.');
    }

    $pdo = getConnection();
    $pwCols = resolveUserPasswordColumns($pdo);
    $pwCol = $pwCols[0] ?? 'password_hash';

    $lookupLower = strtolower($rawUsername);
    $candidateRows = [];
    $seenUserIds = [];

    $addCandidateRow = static function ($r) use (&$candidateRows, &$seenUserIds): void {
        if (!is_array($r) || empty($r['id'])) {
            return;
        }
        $uid = (int) $r['id'];
        if (isset($seenUserIds[$uid])) {
            return;
        }
        $seenUserIds[$uid] = true;
        $candidateRows[] = $r;
    };

    $stmt = $pdo->prepare("
        SELECT * FROM users
        WHERE (
            LOWER(TRIM(COALESCE(username, ''))) = ?
            OR (COALESCE(email, '') != '' AND LOWER(TRIM(email)) = ?)
        )
          AND LOWER(TRIM(COALESCE(status, ''))) = 'active'
        ORDER BY id DESC
        LIMIT 10
    ");
    $stmt->execute([$lookupLower, $lookupLower]);
    $directMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Prioritize exact username matches over email-only matches
    usort($directMatches, static function (array $a, array $b) use ($lookupLower): int {
        $aExact = strtolower(trim((string) ($a['username'] ?? ''))) === $lookupLower ? 1 : 0;
        $bExact = strtolower(trim((string) ($b['username'] ?? ''))) === $lookupLower ? 1 : 0;
        if ($aExact !== $bExact) {
            return $bExact <=> $aExact;
        }
        return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
    });
    foreach ($directMatches as $dm) {
        $addCandidateRow($dm);
    }

    if (empty($candidateRows)) {
        $stStmt = $pdo->prepare("
            SELECT sp.id, sp.user_id, sp.full_name, sp.email, sp.lrn
            FROM student_profiles sp
            WHERE (COALESCE(sp.lrn, '') != '' AND TRIM(sp.lrn) = ?)
               OR (COALESCE(sp.email, '') != '' AND LOWER(TRIM(sp.email)) = ?)
            ORDER BY sp.id DESC
            LIMIT 5
        ");
        $stStmt->execute([$rawUsername, $lookupLower]);
        $stRows = $stStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($stRows as $stRow) {
            if (!empty($stRow['user_id']) && (int)$stRow['user_id'] > 0) {
                $uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND LOWER(TRIM(COALESCE(role, ''))) = 'student' AND LOWER(TRIM(COALESCE(status, ''))) = 'active' LIMIT 1");
                $uStmt->execute([(int)$stRow['user_id']]);
                $addCandidateRow($uStmt->fetch(PDO::FETCH_ASSOC));
            }
            if (!empty($stRow['email'])) {
                $uStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(TRIM(COALESCE(role, ''))) = 'student' AND LOWER(TRIM(COALESCE(email, ''))) = ? AND LOWER(TRIM(COALESCE(status, ''))) = 'active' ORDER BY id DESC LIMIT 3");
                $uStmt->execute([strtolower(trim((string)$stRow['email']))]);
                foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
                    $addCandidateRow($uRow);
                }
            }
        }
    }

    if (empty($candidateRows)) {
        $inactStmt = $pdo->prepare("
            SELECT id, status FROM users
            WHERE LOWER(TRIM(COALESCE(username, ''))) = ?
               OR (COALESCE(email, '') != '' AND LOWER(TRIM(email)) = ?)
            ORDER BY id DESC
            LIMIT 1
        ");
        $inactStmt->execute([$lookupLower, $lookupLower]);
        $inactRow = $inactStmt->fetch(PDO::FETCH_ASSOC);
        if (!$inactRow) {
            $inactSt = $pdo->prepare("
                SELECT u.id, u.status
                FROM student_profiles sp
                INNER JOIN users u ON (
                    u.id = sp.user_id
                    OR (COALESCE(sp.email, '') != '' AND LOWER(TRIM(COALESCE(u.email, ''))) = LOWER(TRIM(sp.email)))
                )
                WHERE (COALESCE(sp.lrn, '') != '' AND TRIM(sp.lrn) = ?)
                   OR (COALESCE(sp.email, '') != '' AND LOWER(TRIM(sp.email)) = ?)
                ORDER BY u.id DESC
                LIMIT 1
            ");
            $inactSt->execute([$rawUsername, $lookupLower]);
            $inactRow = $inactSt->fetch(PDO::FETCH_ASSOC);
        }
        if ($inactRow) {
            $inactStatus = ucfirst(trim((string)($inactRow['status'] ?? '')) ?: 'Disabled');
            try {
                logAudit($pdo, $rawUsername, (int)$inactRow['id'], 'Login Blocked - Deactivated', 'auth', null, 'failed', "Account is {$inactStatus}");
            } catch (Throwable $e) {}
            jsonError("This account is currently {$inactStatus}. Access is disabled. Please contact your school administrator.", 403);
        }

        recordFailedLoginAttempt($rawUsername);
        try {
            logAudit($pdo, $rawUsername, null, 'Login Attempt', 'auth', null, 'failed', 'User not found');
        } catch (Throwable $e) {}
        jsonError('Invalid login credentials.');
    }

    $row = null;
    $verifyResult = ['valid' => false, 'matchedHash' => '', 'needsRehash' => false, 'matchedPlain' => ''];
    foreach ($candidateRows as $candRow) {
        $res = verifyUserPasswordAgainstRow($candRow, $rawPassword, $pwCol);
        if (!empty($res['valid'])) {
            $row = $candRow;
            $verifyResult = $res;
            break;
        }
    }

    if (!$row) {
        $primaryRow = $candidateRows[0];
        $username = (string)($primaryRow['username'] ?? $rawUsername);
        recordFailedLoginAttempt($rawUsername);
        if ($username !== $rawUsername) {
            recordFailedLoginAttempt($username);
        }
        try {
            logAudit($pdo, $username, (int)$primaryRow['id'], 'Login Attempt', 'auth', null, 'failed', 'Invalid password');
        } catch (Throwable $e) {}
        jsonError('Invalid login credentials.');
    }

    $username = (string)$row['username'];
    $matchedHash = (string)($verifyResult['matchedHash'] ?? '');
    $needsRehash = !empty($verifyResult['needsRehash']);
    $matchedPlain = (string)($verifyResult['matchedPlain'] ?? $password);

    $needsColumnSync = false;
    foreach ($pwCols as $colName) {
        if (empty($row[$colName])) {
            $needsColumnSync = true;
            break;
        }
    }

    if ($needsRehash || $needsColumnSync) {
        try {
            $hashToStore = $needsRehash
                ? password_hash($matchedPlain !== '' ? $matchedPlain : $password, PASSWORD_DEFAULT)
                : $matchedHash;
            if ($hashToStore !== '') {
                persistUserPasswordHash($pdo, (int)$row['id'], $hashToStore);
            }
        } catch (Throwable $e) {}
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
            try {
                logAudit($pdo, $username, (int) $row['id'], 'Login Blocked - Incomplete Deployment', 'auth', null, 'failed', $deploymentBlockReason);
            } catch (Throwable $e) {}
            jsonError($deploymentBlockReason, 403);
        }
    }

    $_SESSION['user'] = $sessionData;

    try {
        logAudit($pdo, $username, (int) $row['id'], 'Login', 'auth', null, 'success');
    } catch (Throwable $e) {}

    jsonSuccess($sessionData);

} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    jsonError('Database error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
