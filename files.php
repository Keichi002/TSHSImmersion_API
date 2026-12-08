<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && trim((string)($_GET['action'] ?? '')) === 'download') {
    streamAuthorizedStudentFile();
}

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const MAX_FILE_SIZE = 10 * 1024 * 1024;
const ALLOWED_TYPES = [
    'application/pdf',
    'image/jpeg',
    'image/png',
    'image/jpg',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
];

function uploadsDir(): string
{
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function sanitizeSegment(string $value): string
{
    return preg_replace('/[^a-zA-Z0-9_-]/', '', $value);
}

try {
    $pdo = getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        if (!empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
            $method = strtoupper($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
        } elseif (isset($_POST['_method'])) {
            $method = strtoupper($_POST['_method']);
        }
    }

    try { $pdo->exec("ALTER TABLE files ADD COLUMN student_id INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE files ADD COLUMN student_name VARCHAR(255) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE files ADD COLUMN teacher_id INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE files ADD COLUMN teacher_username VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE files ADD COLUMN version INT NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE files ADD COLUMN remarks TEXT NULL"); } catch (Throwable $e) {}



    
    
    if ($method === 'GET') {
        $sessionUser = getCurrentUserSession();
        $isStudent = ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'student');

        if (isset($_GET['id'])) {
            $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ?');
            $stmt->execute([(int) $_GET['id']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('File not found.', 404);
            }
            if ($isStudent) {
                $myUsername = $sessionUser['username'] ?? '';
                $spStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ?');
                $spStmt->execute([$sessionUser['id'] ?? 0, $sessionUser['email'] ?? '']);
                $mySpId = (int)$spStmt->fetchColumn();

                if ($row['user_id'] !== $myUsername && ($mySpId <= 0 || (int)$row['student_id'] !== $mySpId)) {
                    jsonError('Access Denied: You cannot view documents belonging to another student.', 403);
                }
            }
            jsonSuccess(mapFileRow($row));
        }

        $teacherUser = trim($_GET['teacher_username'] ?? $_GET['teacher'] ?? '');
        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
        $userId = trim($_GET['userId'] ?? ($_GET['user_id'] ?? ($_GET['username'] ?? '')));
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['studentId']) ? (int)$_GET['studentId'] : 0);
        $category = trim($_GET['category'] ?? '');
        $status = trim($_GET['status'] ?? '');

        // If authenticated user is a student, restrict listing strictly to their own files
        // unless a verified teacher/admin actor explicitly queried their advisory files (multi-tab browser session)
        if ($isStudent && ($teacherUser !== '' || $teacherId > 0)) {
            $verifiedTeacher = lookupUserByUsernameOrId($pdo, $teacherUser, $teacherId);
            if ($verifiedTeacher && in_array(strtolower($verifiedTeacher['role'] ?? ''), ['teacher', 'adviser', 'monitor', 'coordinator', 'admin', 'supervisor'], true)) {
                $isStudent = false;
            }
        }
        if ($isStudent) {
            $userId = $sessionUser['username'];
            $studentId = 0;
        }

        $query = 'SELECT * FROM files';
        $params = [];
        $conditions = [];

        $studentConditions = [];
        $studentParams = [];

        if ($studentId > 0) {
            $studentConditions[] = 'files.student_id = ?';
            $studentParams[] = $studentId;

            $studentConditions[] = 'files.student_id IN (SELECT id FROM student_profiles WHERE user_id = ?)';
            $studentParams[] = $studentId;

            $studentConditions[] = 'files.user_id IN (SELECT username FROM users WHERE id = ? OR id IN (SELECT user_id FROM student_profiles WHERE id = ?))';
            $studentParams[] = $studentId;
            $studentParams[] = $studentId;
        }

        if ($userId !== '') {
            $studentConditions[] = 'files.user_id = ?';
            $studentParams[] = $userId;

            $studentConditions[] = 'files.student_name = ?';
            $studentParams[] = $userId;

            $studentConditions[] = 'files.user_id IN (SELECT username FROM users WHERE username = ? OR email = ? OR full_name = ?)';
            $studentParams[] = $userId;
            $studentParams[] = $userId;
            $studentParams[] = $userId;

            $studentConditions[] = 'files.student_id IN (SELECT id FROM student_profiles WHERE email = ? OR full_name = ? OR user_id IN (SELECT id FROM users WHERE username = ? OR email = ?))';
            $studentParams[] = $userId;
            $studentParams[] = $userId;
            $studentParams[] = $userId;
            $studentParams[] = $userId;
        }

        if (!empty($studentConditions)) {
            $conditions[] = '(' . implode(' OR ', $studentConditions) . ')';
            $params = array_merge($params, $studentParams);
        }

        if ($teacherId > 0 || $teacherUser !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser);
            if ($tCtx['isMonitor']) {
                [$monSql, $monParams] = buildStudentMonitorScopeSql('student_profiles', $tCtx);
                $conditions[] = "(
                    files.student_id IN (SELECT id FROM student_profiles WHERE {$monSql})
                    OR files.user_id IN (SELECT email FROM student_profiles WHERE {$monSql})
                    OR files.user_id IN (SELECT full_name FROM student_profiles WHERE {$monSql})
                    OR files.user_id IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ({$monSql})))
                )";
                $params = array_merge($params, $monParams, $monParams, $monParams, $monParams);
            } else {
                $conditions[] = '(
                    files.teacher_id = ? 
                    OR (files.teacher_username = ? AND files.teacher_username != "")
                    OR files.student_id IN (SELECT id FROM student_profiles WHERE (teacher_id = ? AND ? > 0) OR LOWER(TRIM(COALESCE(teacher_username, ""))) = LOWER(TRIM(?)) OR (monitor_id = ? AND ? > 0) OR (monitor_username IS NOT NULL AND monitor_username != "" AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))
                    OR files.user_id IN (SELECT email FROM student_profiles WHERE (teacher_id = ? AND ? > 0) OR LOWER(TRIM(COALESCE(teacher_username, ""))) = LOWER(TRIM(?)) OR (monitor_id = ? AND ? > 0) OR (monitor_username IS NOT NULL AND monitor_username != "" AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))
                    OR files.user_id IN (SELECT full_name FROM student_profiles WHERE (teacher_id = ? AND ? > 0) OR LOWER(TRIM(COALESCE(teacher_username, ""))) = LOWER(TRIM(?)) OR (monitor_id = ? AND ? > 0) OR (monitor_username IS NOT NULL AND monitor_username != "" AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))
                    OR files.user_id IN (SELECT username FROM users WHERE id IN (SELECT user_id FROM student_profiles WHERE user_id IS NOT NULL AND ((teacher_id = ? AND ? > 0) OR LOWER(TRIM(COALESCE(teacher_username, ""))) = LOWER(TRIM(?)) OR (monitor_id = ? AND ? > 0) OR (monitor_username IS NOT NULL AND monitor_username != "" AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))))
                )';
                array_push(
                    $params,
                    $teacherId, $teacherUser,
                    $teacherId, $teacherId, $teacherUser, $teacherId, $teacherId, $teacherUser,
                    $teacherId, $teacherId, $teacherUser, $teacherId, $teacherId, $teacherUser,
                    $teacherId, $teacherId, $teacherUser, $teacherId, $teacherId, $teacherUser,
                    $teacherId, $teacherId, $teacherUser, $teacherId, $teacherId, $teacherUser
                );
            }
        }

        if ($category !== '') {
            $conditions[] = 'category = ?';
            $params[] = $category;
        }
        if ($status !== '' && strtolower($status) !== 'all') {
            $conditions[] = 'status = ?';
            $params[] = $status;
        }

        if (!empty($conditions)) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $query .= ' ORDER BY uploaded_at DESC';
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = array_map('mapFileRow', $stmt->fetchAll());
        jsonSuccess($rows);
    }

    
    
    if ($method === 'POST') {
        if (!isset($_FILES['file'], $_POST['userId'], $_POST['category'], $_POST['documentName'])) {
            jsonError('Missing required upload fields.');
        }

        $upload = $_FILES['file'];
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            jsonError('File upload failed.');
        }
        if ($upload['size'] > MAX_FILE_SIZE) {
            jsonError('File exceeds 10MB limit.');
        }
        $ext = strtolower(pathinfo($upload['name'] ?? '', PATHINFO_EXTENSION));
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];
        if (!in_array($upload['type'], ALLOWED_TYPES, true) && !in_array($ext, $allowedExts, true)) {
            jsonError('File type is not allowed.');
        }

        $userId = trim($_POST['userId']);
        $category = trim($_POST['category']);
        $documentName = trim($_POST['documentName']);

        if ($userId === '' || $category === '' || $documentName === '') {
            jsonError('Invalid upload metadata.');
        }

        $canonicalMap = [
            'application-letter' => 'Application Letter',
            'application letter' => 'Application Letter',
            'resume' => 'Resume',
            'barangay-clearance' => 'Barangay Clearance',
            'barangay clearance' => 'Barangay Clearance',
            'police-clearance' => 'Police Clearance',
            'police clearance' => 'Police Clearance',
            'mayors-clearance' => "Mayor's Clearance",
            'mayor-s-clearance' => "Mayor's Clearance",
            "mayor's clearance" => "Mayor's Clearance",
            'medical-certificate' => 'Medical Certificate',
            'medical certificate' => 'Medical Certificate',
            'parent-consent' => 'Parent Consent',
            'parent consent' => 'Parent Consent',
            'industry-assignment' => 'Industry Assignment',
            'industry assignment' => 'Industry Assignment',
            'certificate-of-completion' => 'Certificate of Completion',
            'certificate of completion' => 'Certificate of Completion',
            'certificate-of-recognition' => 'Certificate of Recognition',
            'certificate of recognition' => 'Certificate of Recognition'
        ];
        $cleanDoc = html_entity_decode(trim($documentName), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleanDoc = str_replace(["\xe2\x80\x99", "\xe2\x80\x98", "\xc2\xb4", '`', '&apos;', '&#x27;', '&#39;'], "'", $cleanDoc);
        $slugKey = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $cleanDoc));
        $slugKey = trim($slugKey, '-');
        $slugKeyNoApos = strtolower(preg_replace('/[^a-z0-9]+/i', '-', str_replace(["'", '"', '`'], '', $cleanDoc)));
        $slugKeyNoApos = trim($slugKeyNoApos, '-');
        $alphaKey = strtolower(preg_replace('/[^a-z0-9]/i', '', $cleanDoc));

        if (isset($canonicalMap[$slugKey])) {
            $documentName = $canonicalMap[$slugKey];
        } elseif (isset($canonicalMap[$slugKeyNoApos])) {
            $documentName = $canonicalMap[$slugKeyNoApos];
        } elseif (isset($canonicalMap[strtolower($cleanDoc)])) {
            $documentName = $canonicalMap[strtolower($cleanDoc)];
        } elseif ($alphaKey === 'mayorsclearance') {
            $documentName = "Mayor's Clearance";
        } else {
            $documentName = $cleanDoc;
        }

        $sessionUser = getCurrentUserSession();
        if ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'student' && !empty($sessionUser['username'])) {
            $userId = $sessionUser['username'];
        }

        $studentProfileIdParam = isset($_POST['studentProfileId']) && $_POST['studentProfileId'] !== ''
            ? (int)$_POST['studentProfileId'] : null;
        $studentDbId = isset($_POST['studentDbId']) && $_POST['studentDbId'] !== ''
            ? (int)$_POST['studentDbId'] : (isset($_POST['student_id']) && $_POST['student_id'] !== '' ? (int)$_POST['student_id'] : null);

        $studentInfo = null;

        // 1. Primary: Resolve strictly by username (avoids users.id vs student_profiles.id collision)
        if ($userId !== '') {
            $studentStmt = $pdo->prepare("
                SELECT sp.id, sp.full_name, sp.email, sp.lrn, sp.teacher_id, sp.teacher_username, sp.user_id, sp.company_assignment
                FROM student_profiles sp
                INNER JOIN users u ON u.id = sp.user_id
                WHERE u.username = ?
                LIMIT 1
            ");
            $studentStmt->execute([$userId]);
            $studentInfo = $studentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$studentInfo) {
                $studentStmt = $pdo->prepare("
                    SELECT id, full_name, email, lrn, teacher_id, teacher_username, user_id, company_assignment
                    FROM student_profiles
                    WHERE email = ? OR full_name = ? OR lrn = ?
                       OR email IN (SELECT email FROM users WHERE username = ? AND email IS NOT NULL AND email != '')
                    LIMIT 1
                ");
                $studentStmt->execute([$userId, $userId, $userId, $userId]);
                $studentInfo = $studentStmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 2. Explicit studentProfileId if provided and still not found
        if (!$studentInfo && $studentProfileIdParam && $studentProfileIdParam > 0) {
            $studentStmt = $pdo->prepare("
                SELECT id, full_name, email, lrn, teacher_id, teacher_username, user_id, company_assignment
                FROM student_profiles
                WHERE id = ?
                LIMIT 1
            ");
            $studentStmt->execute([$studentProfileIdParam]);
            $studentInfo = $studentStmt->fetch(PDO::FETCH_ASSOC);
        }

        // 3. Fallback: If still not found and studentDbId provided, match user_id first before profile id
        if (!$studentInfo && $studentDbId && $studentDbId > 0) {
            $studentStmt = $pdo->prepare("
                SELECT id, full_name, email, lrn, teacher_id, teacher_username, user_id, company_assignment
                FROM student_profiles
                WHERE user_id = ?
                LIMIT 1
            ");
            $studentStmt->execute([$studentDbId]);
            $studentInfo = $studentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$studentInfo) {
                $uStmt = $pdo->prepare("SELECT id, full_name, username, email FROM users WHERE id = ? LIMIT 1");
                $uStmt->execute([$studentDbId]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($uRow) {
                    $uEmail = $uRow['email'] ?? '';
                    $uName = $uRow['full_name'] ?? '';
                    $spStmt = $pdo->prepare("
                        SELECT id, full_name, email, lrn, teacher_id, teacher_username, user_id, company_assignment
                        FROM student_profiles
                        WHERE user_id = ? OR (email = ? AND ? != '') OR (full_name = ? AND ? != '')
                        LIMIT 1
                    ");
                    $spStmt->execute([(int)$uRow['id'], $uEmail, $uEmail, $uName, $uName]);
                    $studentInfo = $spStmt->fetch(PDO::FETCH_ASSOC);
                }
            }

            if (!$studentInfo) {
                $studentStmt = $pdo->prepare("
                    SELECT id, full_name, email, lrn, teacher_id, teacher_username, user_id, company_assignment
                    FROM student_profiles
                    WHERE id = ?
                    LIMIT 1
                ");
                $studentStmt->execute([$studentDbId]);
                $studentInfo = $studentStmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 4. Resolve canonical username from users table
        $actualUserId = $userId;
        if (!$studentInfo) {
            $uStmt = $pdo->prepare("SELECT id, full_name, username, email FROM users WHERE username = ? OR email = ? OR id = ? LIMIT 1");
            $uStmt->execute([$userId, $userId, (int)$userId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $actualUserId = $uRow['username'];
                $studentName = $uRow['full_name'] ?: $uRow['username'];
            }
        } else {
            $uStmt = $pdo->prepare("SELECT username FROM users WHERE id = ? OR (email = ? AND ? != '') LIMIT 1");
            $uStmt->execute([$studentInfo['user_id'] ?? 0, $studentInfo['email'] ?? '', $studentInfo['email'] ?? '']);
            $canonicalUser = $uStmt->fetchColumn();
            if ($canonicalUser) {
                $actualUserId = $canonicalUser;
            }
        }

        $studentId = $studentInfo ? (int)$studentInfo['id'] : null;
        $studentName = $studentInfo ? $studentInfo['full_name'] : ($studentName ?? $userId);
        $teacherId = $studentInfo && !empty($studentInfo['teacher_id']) ? (int)$studentInfo['teacher_id'] : null;
        $teacherUsername = $studentInfo && !empty($studentInfo['teacher_username']) ? $studentInfo['teacher_username'] : null;
        $userId = $actualUserId;

        if ($teacherId && !$teacherUsername) {
            $tStmt = $pdo->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
            $tStmt->execute([$teacherId]);
            $teacherUsername = $tStmt->fetchColumn() ?: null;
        } elseif (!$teacherId && $teacherUsername) {
            $tStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
            $tStmt->execute([$teacherUsername]);
            $teacherId = (int)$tStmt->fetchColumn() ?: null;
        }

        if (!$studentInfo || !$teacherId) {
            error_log("Warning: File upload by user '{$userId}' (studentId: " . ($studentId ?? 'null') . ") could not resolve assigned teacher. Assigned teacherId: " . ($teacherId ?? 'null'));
        }

        $replaceFileId = !empty($_POST['replaceFileId']) && is_numeric($_POST['replaceFileId']) ? (int)$_POST['replaceFileId'] : null;
        if ($replaceFileId) {
            $oldStmt = $pdo->prepare("SELECT id, file_path FROM files WHERE id = ? AND (user_id = ? OR student_id = ?)");
            $oldStmt->execute([$replaceFileId, $userId, $studentId]);
            $oldRow = $oldStmt->fetch();
            if ($oldRow) {
                if (!empty($oldRow['file_path']) && file_exists($oldRow['file_path'])) {
                    @unlink($oldRow['file_path']);
                }
                $delStmt = $pdo->prepare("DELETE FROM files WHERE id = ?");
                $delStmt->execute([$oldRow['id']]);
            }
        } else {
            
            $oldStmt = $pdo->prepare("
                SELECT id, file_path FROM files 
                WHERE (user_id = ? OR student_id = ?) 
                  AND document_name = ? 
                  AND status != 'approved'
            ");
            $oldStmt->execute([$userId, $studentId, $documentName]);
            $oldFiles = $oldStmt->fetchAll();
            foreach ($oldFiles as $oldRow) {
                $oldDiskPath = !empty($oldRow['file_path']) ? resolveStoredUploadPath((string)$oldRow['file_path']) : null;
                if ($oldDiskPath) {
                    @unlink($oldDiskPath);
                }
                $delStmt = $pdo->prepare("DELETE FROM files WHERE id = ?");
                $delStmt->execute([$oldRow['id']]);
            }
        }

        $vStmt = $pdo->prepare("SELECT COUNT(*) FROM files WHERE (user_id = ? OR student_id = ?) AND document_name = ?");
        $vStmt->execute([$userId, $studentId, $documentName]);
        $prevCount = (int)$vStmt->fetchColumn();
        $version = $prevCount + 1;

        $safeUserId = sanitizeSegment($userId);
        $userDir = uploadsDir() . '/' . $safeUserId;
        if (!is_dir($userDir)) {
            mkdir($userDir, 0755, true);
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($upload['name']));
        $storedName = uniqid('file_', true) . '_' . $safeName;
        $destination = $userDir . '/' . $storedName;

        if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            if (!copy($upload['tmp_name'], $destination)) {
                jsonError('Unable to save uploaded file.', 500);
            }
        }

        $storedRelativePath = 'uploads/' . $safeUserId . '/' . $storedName;
        $remarks = trim($_POST['remarks'] ?? '');
        $stmt = $pdo->prepare(
            'INSERT INTO files (user_id, student_id, student_name, teacher_id, teacher_username, category, document_name, file_name, file_type, file_size, file_path, version, status, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", ?)'
        );
        $stmt->execute([
            $userId,
            $studentId,
            $studentName,
            $teacherId,
            $teacherUsername,
            $category,
            $documentName,
            $upload['name'],
            $upload['type'],
            (int) $upload['size'],
            $storedRelativePath,
            $version,
            $remarks !== '' ? $remarks : null
        ]);

        $id = (int) $pdo->lastInsertId();
        logAudit($pdo, $userId, $studentId, 'Upload Document - ' . $documentName, 'file', $id, 'success', "Uploaded file: {$upload['name']} (v{$version})");

        $teacherNotifUsername = $teacherUsername;
        $teacherNotifRole = 'teacher';
        if ($teacherId || $teacherUsername) {
            $tRoleStmt = $pdo->prepare("SELECT username, role, sub_role FROM users WHERE (? IS NOT NULL AND id = ?) OR (? IS NOT NULL AND LOWER(TRIM(username)) = LOWER(TRIM(?))) LIMIT 1");
            $tRoleStmt->execute([$teacherId, $teacherId, $teacherUsername, $teacherUsername]);
            $tUserRow = $tRoleStmt->fetch(PDO::FETCH_ASSOC);
            if ($tUserRow) {
                $resolvedRole = strtolower(trim((string)($tUserRow['role'] ?? '')));
                $resolvedSub = strtolower(trim((string)($tUserRow['sub_role'] ?? '')));
                if ($resolvedRole === 'supervisor') {
                    // Supervisors must never receive student document submission notifications
                    $teacherNotifUsername = null;
                } else {
                    $teacherNotifUsername = $tUserRow['username'] ?: $teacherUsername;
                    $teacherNotifRole = ($resolvedRole === 'monitor' || $resolvedSub === 'monitor') ? 'monitor' : 'teacher';
                }
            }
        }

        if ($teacherNotifUsername) {
            createNotification(
                $pdo,
                $teacherNotifUsername,
                $teacherNotifRole,
                'document_submitted',
                'New document submitted',
                "{$studentName} submitted {$documentName} (v{$version}) for review.",
                $id
            );
        }

        $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapFileRow($stmt->fetch()));
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        $input = getJsonInput();
        if (empty($input)) {
            $rawBody = file_get_contents('php://input');
            $input = json_decode($rawBody, true) ?? [];
            if (empty($input)) {
                parse_str($rawBody, $input);
            }
        }
        $actor = requireAuth(['teacher', 'admin', 'supervisor', 'monitor', 'adviser', 'coordinator']);

        $id = isset($_GET['id']) ? (int) $_GET['id'] : (isset($input['id']) ? (int)$input['id'] : 0);
        $ids = [];
        if (!empty($input['ids']) && is_array($input['ids'])) {
            $ids = array_values(array_filter(array_map('intval', $input['ids']), fn($x) => $x > 0));
        } elseif ($id > 0) {
            $ids = [$id];
        }

        $status = strtolower(trim($input['status'] ?? $_POST['status'] ?? ''));
        $remarks = trim($input['remarks'] ?? $_POST['remarks'] ?? '');

        if ($status === 'returned' || $status === 'needs revision') {
            $status = 'rejected';
        }

        if (empty($ids) || !in_array($status, ['pending', 'approved', 'rejected'], true)) {
            jsonError('Invalid status update request.');
        }

        if ($status === 'rejected' && $remarks === '') {
            jsonError('A revision reason is required when returning a document for revision.', 422);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($status === 'approved') {
            $curStmt = $pdo->prepare("SELECT id, status, document_name FROM files WHERE id IN ($placeholders)");
            $curStmt->execute($ids);
            foreach ($curStmt->fetchAll(PDO::FETCH_ASSOC) as $curRow) {
                $curStatus = strtolower(trim((string)($curRow['status'] ?? '')));
                if (in_array($curStatus, ['rejected', 'returned'], true)) {
                    $docLabel = $curRow['document_name'] ?: 'Document';
                    jsonError("Cannot approve '{$docLabel}': this document was already denied. The student must re-upload a new version first.", 400);
                }
            }
        }
        if ($remarks !== '') {
            $stmt = $pdo->prepare("UPDATE files SET status = ?, remarks = ? WHERE id IN ($placeholders)");
            $stmt->execute(array_merge([$status, $remarks], $ids));
        } else {
            $stmt = $pdo->prepare("UPDATE files SET status = ? WHERE id IN ($placeholders)");
            $stmt->execute(array_merge([$status], $ids));
        }

        $actor = actorFromRequest($input);
        logAudit($pdo, $actor['username'], $actor['userId'], 'Updated Document Status - ' . ucfirst($status), 'file', count($ids) === 1 ? $ids[0] : null, 'success', "Marked " . count($ids) . " file(s) as {$status}" . ($remarks ? " Remarks: {$remarks}" : ""));

        $stmt = $pdo->prepare("SELECT * FROM files WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $updatedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($updatedRows as $row) {
            $rowId = (int)$row['id'];
            $studentTarget = $row['user_id'] ?? '';
            $docName = $row['document_name'] ?? 'Document';
            $verStr = !empty($row['version']) ? " (v{$row['version']})" : "";
            $statusDisplay = ($status === 'approved') ? 'approved' : 'returned for revision';
            $notifTitle = ($status === 'approved') ? 'Document Approved' : 'Document Needs Revision';
            $notifMsg = "Your {$docName}{$verStr} was {$statusDisplay}." . ($remarks ? " Remarks: {$remarks}" : "");

            if ($status === 'approved') {
                logActivity($pdo, $actor['username'], 'teacher', 'document_approved', 'Document approved', "Approved {$docName} for " . ($row['student_name'] ?? 'student'), $rowId);
            }

            $resolvedUsername = $studentTarget;
            if (strpos($studentTarget, '@') !== false) {
                $lookupStmt = $pdo->prepare('SELECT username FROM users WHERE email = ? LIMIT 1');
                $lookupStmt->execute([$studentTarget]);
                $foundUser = $lookupStmt->fetch(PDO::FETCH_ASSOC);
                $resolvedUsername = $foundUser['username'] ?? explode('@', $studentTarget)[0];
            }
            if ($resolvedUsername !== '') {
                createNotification(
                    $pdo,
                    $resolvedUsername,
                    'student',
                    'document_reviewed',
                    $notifTitle,
                    $notifMsg,
                    $rowId
                );
            }
        }

        if (count($updatedRows) === 1) {
            jsonSuccess(mapFileRow($updatedRows[0]));
        } else {
            jsonSuccess(array_map('mapFileRow', $updatedRows));
        }
    }

    
    
    if ($method === 'DELETE') {
        $actor = requireAuth(['admin', 'teacher', 'student']);
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Invalid file ID.');
        }

        $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            jsonError('File not found.', 404);
        }

        $actorRole = strtolower($actor['role'] ?? '');
        $actorUsername = $actor['username'] ?? '';
        $actorUserId = (int)($actor['id'] ?? 0);

        if ($actorRole === 'student') {
            if ($row['user_id'] !== $actorUsername && (int)$row['student_id'] !== $actorUserId) {
                jsonError('Unauthorized: You can only delete your own files.', 403);
            }
        }

        if (strtolower((string)($row['status'] ?? '')) === 'approved') {
            jsonError('This document has already been approved and cannot be unsubmitted.', 400);
        }

        $diskPath = resolveStoredUploadPath((string)($row['file_path'] ?? ''));
        if ($diskPath) {
            unlink($diskPath);
        }

        $stmt = $pdo->prepare('DELETE FROM files WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database')) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    handleDatabaseException($e, 'File operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
