<?php
// =========================================================================
// DepEd Work Immersion Portal — Supervisor Personal Info & ID Verification API
// =========================================================================
// Compliant with Republic Act No. 10173 (Philippine Data Privacy Act of 2012)
// Server-side AES-256-CBC encryption for sensitive government identifiers.
// =========================================================================

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/config/verification_secret.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Encryption helpers
function svEncryptData(string $plainText): string {
    $clean = trim($plainText);
    if ($clean === '') return '';
    $key = hash('sha256', SUPERVISOR_DATA_ENCRYPTION_KEY, true);
    $iv = openssl_random_pseudo_bytes(16);
    $cipherText = openssl_encrypt($clean, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $cipherText);
}

function svDecryptData(string $encodedText): string {
    $clean = trim($encodedText);
    if ($clean === '') return '';
    $key = hash('sha256', SUPERVISOR_DATA_ENCRYPTION_KEY, true);
    $raw = base64_decode($clean, true);
    if ($raw === false || strlen($raw) < 17) return '';
    $iv = substr($raw, 0, 16);
    $cipherText = substr($raw, 16);
    $decrypted = openssl_decrypt($cipherText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    return $decrypted !== false ? $decrypted : '';
}

function svMaskTin(?string $plainTin, ?string $last4 = null): string {
    if (!$plainTin && !$last4) return '';
    $l4 = $last4 ?: substr(preg_replace('/\D/', '', (string)$plainTin), -4);
    if (strlen($l4) < 3) return '***-***-***-***';
    return '***-***-***-' . $l4;
}

function svMaskIdNumber(?string $plainId, ?string $last4 = null): string {
    if (!$plainId && !$last4) return '';
    $l4 = $last4 ?: substr(trim((string)$plainId), -4);
    return '***-***-' . $l4;
}

function svFormatTin(string $rawDigits): string {
    $digits = preg_replace('/\D/', '', $rawDigits);
    if (strlen($digits) === 9) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 3);
    } elseif (strlen($digits) === 12) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 3) . '-' . substr($digits, 9, 3);
    }
    return $rawDigits;
}

function svStripExifAndSave(string $sourcePath, string $destPath, string $mime): bool {
    if ($mime === 'application/pdf') {
        return move_uploaded_file($sourcePath, $destPath);
    }

    if ($mime === 'image/jpeg') {
        $img = @imagecreatefromjpeg($sourcePath);
        if ($img) {
            $success = imagejpeg($img, $destPath, 92);
            imagedestroy($img);
            return $success;
        }
    } elseif ($mime === 'image/png') {
        $img = @imagecreatefrompng($sourcePath);
        if ($img) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $success = imagepng($img, $destPath, 8);
            imagedestroy($img);
            return $success;
        }
    }

    // Fallback if GD is unavailable
    return move_uploaded_file($sourcePath, $destPath);
}

function svEnsureVerificationTables(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'supervisor_verifications'");
        $hasMain = $chk && $chk->fetchColumn();
        $chkLog = $pdo->query("SHOW TABLES LIKE 'supervisor_verification_audit_logs'");
        $hasLog = $chkLog && $chkLog->fetchColumn();
        if ($hasMain && $hasLog) {
            return;
        }
    } catch (Throwable $e) {
        // Proceed to CREATE TABLE IF NOT EXISTS fallback
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `supervisor_verifications` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `supervisor_user_id` INT NOT NULL UNIQUE,
          `first_name` VARCHAR(100) NULL,
          `middle_name` VARCHAR(100) NULL,
          `last_name` VARCHAR(100) NULL,
          `suffix` VARCHAR(20) NULL,
          `date_of_birth` DATE NULL,
          `sex` VARCHAR(30) NULL,
          `civil_status` VARCHAR(30) NULL,
          `citizenship` VARCHAR(50) DEFAULT 'Filipino',
          `tin_encrypted` TEXT NULL,
          `tin_last4` VARCHAR(4) NULL,
          `id_type` VARCHAR(100) NULL,
          `id_number_encrypted` TEXT NULL,
          `id_number_last4` VARCHAR(4) NULL,
          `id_expiry_date` DATE NULL,
          `id_no_expiry` TINYINT(1) DEFAULT 0,
          `issuing_authority` VARCHAR(150) NULL,
          `id_front_path` VARCHAR(255) NULL,
          `id_back_path` VARCHAR(255) NULL,
          `id_front_mime` VARCHAR(50) NULL,
          `id_back_mime` VARCHAR(50) NULL,
          `status` ENUM('draft', 'submitted', 'verified', 'returned') NOT NULL DEFAULT 'draft',
          `reviewer_remarks` TEXT NULL,
          `reviewed_by` INT NULL,
          `reviewed_at` DATETIME NULL,
          `submitted_at` DATETIME NULL,
          `consent_at` DATETIME NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          INDEX `idx_sv_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `supervisor_verification_audit_logs` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `verification_id` INT NULL,
          `actor_user_id` INT NOT NULL,
          `actor_username` VARCHAR(60) NOT NULL,
          `actor_role` VARCHAR(30) NOT NULL,
          `action` VARCHAR(60) NOT NULL,
          `details` TEXT NULL,
          `ip_address` VARCHAR(45) NULL,
          `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          INDEX `idx_sval_action` (`action`),
          INDEX `idx_sval_actor` (`actor_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

try {
    $pdo = getConnection();
    svEnsureVerificationTables($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $jsonInput = getJsonInput();
    $actor = requireAuth(['supervisor', 'admin', 'teacher', 'monitor', 'adviser']);
    $actorRole = strtolower($actor['role'] ?? 'guest');

    if ($actorRole === 'guest') {
        jsonError('Unauthorized. Session expired or not logged in.', 401);
    }

    // Resolve supervisor user ID
    $sessId = (int)($actor['id'] ?? 0);
    $sessUsername = trim($actor['username'] ?? '');
    $uStmt = $pdo->prepare('SELECT id, username, role, full_name AS display_name, company_assignment AS company, email FROM users WHERE (? > 0 AND id = ?) OR (? != "" AND LOWER(TRIM(username)) = LOWER(TRIM(?))) LIMIT 1');
    $uStmt->execute([$sessId, $sessId, $sessUsername, $sessUsername]);
    $currentUserRecord = $uStmt->fetch(PDO::FETCH_ASSOC);

    if (!$currentUserRecord) {
        jsonError('User account not found.', 404);
    }

    $actualUserId = (int)$currentUserRecord['id'];
    $actorRole = strtolower($currentUserRecord['role'] ?? $actorRole);
    $action = trim((string)($_GET['action'] ?? ($_POST['action'] ?? ($jsonInput['action'] ?? ''))));

    // =========================================================================
    // 1. GET: FETCH CURRENT SUPERVISOR'S SHEET
    // =========================================================================
    if ($method === 'GET' && ($action === 'get_my_sheet' || $action === '')) {
        if ($actorRole !== 'supervisor') {
            jsonError('This endpoint is reserved for accredited supervisors.', 403);
        }

        $vStmt = $pdo->prepare('SELECT * FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1');
        $vStmt->execute([$actualUserId]);
        $row = $vStmt->fetch(PDO::FETCH_ASSOC);

        $displayName = $currentUserRecord['display_name'] ?? '';
        $nameParts = explode(' ', $displayName);
        $defaultFirst = $nameParts[0] ?? '';
        $defaultLast = count($nameParts) > 1 ? end($nameParts) : '';

        if (!$row) {
            // Uninitialized sheet
            jsonSuccess([
                'initialized' => false,
                'status' => 'pending',
                'company_name' => $currentUserRecord['company'] ?? 'Partner Enterprise',
                'username' => $currentUserRecord['username'],
                'first_name' => $defaultFirst,
                'middle_name' => '',
                'last_name' => $defaultLast,
                'suffix' => 'None',
                'date_of_birth' => '',
                'age' => null,
                'sex' => '',
                'civil_status' => '',
                'citizenship' => 'Filipino',
                'tin_masked' => '',
                'tin_formatted' => '',
                'has_tin' => false,
                'id_type' => '',
                'id_number_masked' => '',
                'has_id_number' => false,
                'id_expiry_date' => '',
                'id_no_expiry' => false,
                'issuing_authority' => '',
                'has_front' => false,
                'has_back' => false,
                'front_filename' => '',
                'back_filename' => '',
                'reviewer_remarks' => '',
                'consent_at' => null,
                'is_locked' => false
            ]);
            exit;
        }

        $isLocked = in_array($row['status'], ['submitted', 'verified']);
        $includeSensitive = isset($_GET['include_sensitive']) && $_GET['include_sensitive'] === '1' && !$isLocked;

        $tinPlain = '';
        $idPlain = '';
        if ($includeSensitive || !$isLocked) {
            $tinPlain = svDecryptData((string)$row['tin_encrypted']);
            $idPlain = svDecryptData((string)$row['id_number_encrypted']);
        }

        // Calculate Age if DOB available
        $age = null;
        if (!empty($row['date_of_birth']) && $row['date_of_birth'] !== '0000-00-00') {
            $dobObj = new DateTime($row['date_of_birth']);
            $nowObj = new DateTime('today');
            $age = $dobObj->diff($nowObj)->y;
        }

        jsonSuccess([
            'initialized' => true,
            'id' => (int)$row['id'],
            'status' => $row['status'] ?: 'draft',
            'company_name' => $currentUserRecord['company'] ?? 'Partner Enterprise',
            'username' => $currentUserRecord['username'],
            'first_name' => $row['first_name'] ?? $defaultFirst,
            'middle_name' => $row['middle_name'] ?? '',
            'last_name' => $row['last_name'] ?? $defaultLast,
            'suffix' => $row['suffix'] ?: 'None',
            'date_of_birth' => $row['date_of_birth'] ?? '',
            'age' => $age,
            'sex' => $row['sex'] ?? '',
            'civil_status' => $row['civil_status'] ?? '',
            'citizenship' => $row['citizenship'] ?: 'Filipino',
            'tin_masked' => svMaskTin($tinPlain, $row['tin_last4']),
            'tin_plain' => $includeSensitive ? svFormatTin($tinPlain) : '',
            'has_tin' => !empty($row['tin_encrypted']),
            'id_type' => $row['id_type'] ?? '',
            'id_number_masked' => svMaskIdNumber($idPlain, $row['id_number_last4']),
            'id_number_plain' => $includeSensitive ? $idPlain : '',
            'has_id_number' => !empty($row['id_number_encrypted']),
            'id_expiry_date' => $row['id_expiry_date'] ?? '',
            'id_no_expiry' => (bool)$row['id_no_expiry'],
            'issuing_authority' => $row['issuing_authority'] ?? '',
            'has_front' => !empty($row['id_front_path']),
            'has_back' => !empty($row['id_back_path']),
            'front_filename' => $row['id_front_path'] ?? '',
            'back_filename' => $row['id_back_path'] ?? '',
            'front_url' => !empty($row['id_front_path']) ? 'api/supervisor-verification-file.php?file=' . urlencode($row['id_front_path']) . '&type=front' : '',
            'back_url' => !empty($row['id_back_path']) ? 'api/supervisor-verification-file.php?file=' . urlencode($row['id_back_path']) . '&type=back' : '',
            'reviewer_remarks' => $row['reviewer_remarks'] ?? '',
            'reviewed_at' => $row['reviewed_at'],
            'submitted_at' => $row['submitted_at'],
            'consent_at' => $row['consent_at'],
            'is_locked' => $isLocked
        ]);
        exit;
    }

    // =========================================================================
    // 2. POST: SAVE DRAFT
    // =========================================================================
    if ($method === 'POST' && ($action === 'save_draft' || $action === 'save')) {
        if ($actorRole !== 'supervisor') {
            jsonError('Forbidden. Only supervisors can save their verification sheet.', 403);
        }

        // Check if currently locked
        $cStmt = $pdo->prepare('SELECT status, tin_encrypted, id_number_encrypted FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1');
        $cStmt->execute([$actualUserId]);
        $existing = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && in_array($existing['status'], ['submitted', 'verified'])) {
            jsonError('This sheet has already been submitted and cannot be modified while under review.', 400);
        }

        $input = getJsonInput();
        $firstName = formatFormalTitleCase($input['first_name'] ?? '');
        $middleName = formatFormalTitleCase($input['middle_name'] ?? '');
        $lastName = formatFormalTitleCase($input['last_name'] ?? '');
        $suffix = trim($input['suffix'] ?? 'None');
        $dob = trim($input['date_of_birth'] ?? '');
        $sex = trim($input['sex'] ?? '');
        $civilStatus = trim($input['civil_status'] ?? '');
        $citizenship = formatFormalTitleCase($input['citizenship'] ?? 'Filipino');
        $tinInput = trim($input['tin'] ?? '');
        $idType = trim($input['id_type'] ?? '');
        $idNumberInput = trim($input['id_number'] ?? '');
        $idExpiryDate = trim($input['id_expiry_date'] ?? '');
        $idNoExpiry = !empty($input['id_no_expiry']) ? 1 : 0;
        $issuingAuthority = trim($input['issuing_authority'] ?? '');
        $consentGiven = !empty($input['consent']);

        // Format and encrypt TIN if provided
        $tinDigits = preg_replace('/\D/', '', $tinInput);
        $tinEncrypted = $existing['tin_encrypted'] ?? null;
        $tinLast4 = null;
        if ($tinDigits !== '') {
            $tinEncrypted = svEncryptData($tinDigits);
            $tinLast4 = substr($tinDigits, -4);
        }

        // Format and encrypt ID number if provided
        $idNumberClean = trim($idNumberInput);
        $idEncrypted = $existing['id_number_encrypted'] ?? null;
        $idLast4 = null;
        if ($idNumberClean !== '' && !str_starts_with($idNumberClean, '***')) {
            $idEncrypted = svEncryptData($idNumberClean);
            $idLast4 = substr($idNumberClean, -4);
        }

        // Normalize DOB and Expiry
        $dobVal = ($dob && $dob !== '0000-00-00') ? $dob : null;
        $expiryVal = ($idExpiryDate && $idExpiryDate !== '0000-00-00') ? $idExpiryDate : null;

        if ($existing) {
            $uSql = '
                UPDATE supervisor_verifications SET
                    first_name = ?,
                    middle_name = ?,
                    last_name = ?,
                    suffix = ?,
                    date_of_birth = ?,
                    sex = ?,
                    civil_status = ?,
                    citizenship = ?,
                    tin_encrypted = COALESCE(?, tin_encrypted),
                    tin_last4 = COALESCE(?, tin_last4),
                    id_type = ?,
                    id_number_encrypted = COALESCE(?, id_number_encrypted),
                    id_number_last4 = COALESCE(?, id_number_last4),
                    id_expiry_date = ?,
                    id_no_expiry = ?,
                    issuing_authority = ?,
                    consent_at = CASE WHEN ? = 1 AND consent_at IS NULL THEN NOW() ELSE consent_at END,
                    status = CASE WHEN status = "returned" THEN "draft" ELSE status END
                WHERE supervisor_user_id = ?
            ';
            $uP = $pdo->prepare($uSql);
            $uP->execute([
                $firstName, $middleName, $lastName, $suffix,
                $dobVal, $sex, $civilStatus, $citizenship,
                $tinEncrypted, $tinLast4,
                $idType,
                $idEncrypted, $idLast4,
                $expiryVal, $idNoExpiry, $issuingAuthority,
                $consentGiven ? 1 : 0,
                $actualUserId
            ]);
        } else {
            $iSql = '
                INSERT INTO supervisor_verifications (
                    supervisor_user_id, first_name, middle_name, last_name, suffix,
                    date_of_birth, sex, civil_status, citizenship,
                    tin_encrypted, tin_last4, id_type, id_number_encrypted, id_number_last4,
                    id_expiry_date, id_no_expiry, issuing_authority, status, consent_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, "draft", CASE WHEN ? = 1 THEN NOW() ELSE NULL END
                )
            ';
            $iP = $pdo->prepare($iSql);
            $iP->execute([
                $actualUserId, $firstName, $middleName, $lastName, $suffix,
                $dobVal, $sex, $civilStatus, $citizenship,
                $tinEncrypted, $tinLast4, $idType, $idEncrypted, $idLast4,
                $expiryVal, $idNoExpiry, $issuingAuthority,
                $consentGiven ? 1 : 0
            ]);
        }

        jsonSuccess([
            'message' => 'Draft saved successfully.',
            'has_tin' => !empty($tinEncrypted),
            'has_id_number' => !empty($idEncrypted)
        ]);
        exit;
    }

    // =========================================================================
    // 3. POST: UPLOAD DOCUMENT (FRONT OR BACK)
    // =========================================================================
    if ($method === 'POST' && $action === 'upload_document') {
        if ($actorRole !== 'supervisor') {
            jsonError('Forbidden.', 403);
        }

        $type = strtolower(trim($_POST['type'] ?? 'front'));
        if (!in_array($type, ['front', 'back'])) {
            jsonError('Invalid document slot. Must be front or back.', 400);
        }

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            jsonError('No file uploaded or upload error occurred.', 400);
        }

        $file = $_FILES['file'];
        $maxBytes = 10 * 1024 * 1024; // 10MB
        if ($file['size'] > $maxBytes) {
            jsonError('File exceeds the 10 MB maximum size limit.', 400);
        }

        // Validate real MIME type
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $realMime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        $allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'];
        if (!in_array($realMime, $allowedMimes)) {
            jsonError('Invalid file type (' . htmlspecialchars($realMime) . '). Allowed: JPG, PNG, PDF.', 400);
        }

        // Verify magic bytes
        $handle = fopen($file['tmp_name'], 'rb');
        $headerBytes = fread($handle, 8);
        fclose($handle);

        $isValidMagic = false;
        if ($realMime === 'application/pdf' && str_starts_with($headerBytes, '%PDF')) {
            $isValidMagic = true;
        } elseif ($realMime === 'image/jpeg' && str_starts_with($headerBytes, "\xFF\xD8\xFF")) {
            $isValidMagic = true;
        } elseif ($realMime === 'image/png' && str_starts_with($headerBytes, "\x89PNG\r\n\x1a\n")) {
            $isValidMagic = true;
        }

        if (!$isValidMagic) {
            jsonError('Corrupted or forged file signature. Please upload a genuine JPG, PNG or PDF document.', 400);
        }

        $ext = ($realMime === 'application/pdf') ? 'pdf' : (($realMime === 'image/png') ? 'png' : 'jpg');
        $randomName = 'id_' . bin2hex(random_bytes(16)) . '.' . $ext;
        $destDir = __DIR__ . '/storage/supervisor_ids';
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }
        $destPath = $destDir . '/' . $randomName;

        // Strip EXIF metadata and move
        $saved = svStripExifAndSave($file['tmp_name'], $destPath, $realMime);
        if (!$saved) {
            jsonError('Failed to process and store ID document safely.', 500);
        }

        // Ensure record exists and update path
        $fieldPath = ($type === 'front') ? 'id_front_path' : 'id_back_path';
        $fieldMime = ($type === 'front') ? 'id_front_mime' : 'id_back_mime';

        // Delete old file if present
        $oldStmt = $pdo->prepare("SELECT {$fieldPath} FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1");
        $oldStmt->execute([$actualUserId]);
        $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);
        if ($oldRow && !empty($oldRow[$fieldPath])) {
            $oldFile = $destDir . '/' . basename($oldRow[$fieldPath]);
            if (file_exists($oldFile)) {
                @unlink($oldFile);
            }
        }

        if ($oldRow) {
            $upStmt = $pdo->prepare("UPDATE supervisor_verifications SET {$fieldPath} = ?, {$fieldMime} = ? WHERE supervisor_user_id = ?");
            $upStmt->execute([$randomName, $realMime, $actualUserId]);
        } else {
            $inStmt = $pdo->prepare("INSERT INTO supervisor_verifications (supervisor_user_id, {$fieldPath}, {$fieldMime}, status) VALUES (?, ?, ?, 'draft')");
            $inStmt->execute([$actualUserId, $randomName, $realMime]);
        }

        jsonSuccess([
            'message' => ucfirst($type) . ' ID document attached successfully.',
            'type' => $type,
            'filename' => $randomName,
            'mime' => $realMime,
            'view_url' => 'api/supervisor-verification-file.php?file=' . urlencode($randomName) . '&type=' . $type
        ]);
        exit;
    }

    // =========================================================================
    // 4. POST: REMOVE DOCUMENT
    // =========================================================================
    if ($method === 'POST' && $action === 'remove_document') {
        if ($actorRole !== 'supervisor') {
            jsonError('Forbidden.', 403);
        }

        $input = getJsonInput();
        $type = strtolower(trim($input['type'] ?? 'front'));
        if (!in_array($type, ['front', 'back'])) {
            jsonError('Invalid type.', 400);
        }

        $fieldPath = ($type === 'front') ? 'id_front_path' : 'id_back_path';
        $fieldMime = ($type === 'front') ? 'id_front_mime' : 'id_back_mime';
        $destDir = __DIR__ . '/storage/supervisor_ids';

        $oldStmt = $pdo->prepare("SELECT status, {$fieldPath} FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1");
        $oldStmt->execute([$actualUserId]);
        $row = $oldStmt->fetch(PDO::FETCH_ASSOC);

        if ($row && in_array($row['status'], ['submitted', 'verified'])) {
            jsonError('Cannot remove documents while submission is locked.', 400);
        }

        if ($row && !empty($row[$fieldPath])) {
            $oldFile = $destDir . '/' . basename($row[$fieldPath]);
            if (file_exists($oldFile)) {
                @unlink($oldFile);
            }
            $uStmt = $pdo->prepare("UPDATE supervisor_verifications SET {$fieldPath} = NULL, {$fieldMime} = NULL WHERE supervisor_user_id = ?");
            $uStmt->execute([$actualUserId]);
        }

        jsonSuccess(['message' => ucfirst($type) . ' document removed.']);
        exit;
    }

    // =========================================================================
    // 5. POST: SUBMIT SHEET FOR VERIFICATION
    // =========================================================================
    if ($method === 'POST' && ($action === 'submit' || $action === 'verify_authenticity')) {
        if ($actorRole !== 'supervisor') {
            jsonError('Forbidden.', 403);
        }

        $rowStmt = $pdo->prepare('SELECT * FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1');
        $rowStmt->execute([$actualUserId]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            jsonError('Please save your personal background details first.', 400);
        }

        $missing = [];

        // 1. Consent
        if (empty($row['consent_at'])) {
            $missing[] = 'Data privacy consent agreement';
        }

        // 2. Personal Background validation
        if (empty(trim($row['first_name'] ?? ''))) $missing[] = 'First Name';
        if (empty(trim($row['last_name'] ?? ''))) $missing[] = 'Last Name';

        $dob = $row['date_of_birth'] ?? '';
        if (empty($dob) || $dob === '0000-00-00') {
            $missing[] = 'Date of Birth';
        } else {
            $dobObj = new DateTime($dob);
            $nowObj = new DateTime('today');
            if ($dobObj > $nowObj) {
                $missing[] = 'Date of birth cannot be in the future';
            } elseif ($dobObj->diff($nowObj)->y < 18) {
                $missing[] = 'Supervisor must be at least 18 years of age';
            }
        }

        if (empty(trim($row['sex'] ?? ''))) $missing[] = 'Sex / Gender';
        if (empty(trim($row['civil_status'] ?? ''))) $missing[] = 'Civil Status';
        if (empty(trim($row['citizenship'] ?? ''))) $missing[] = 'Citizenship';

        // 3. TIN Checklist Item
        if (empty($row['tin_encrypted'])) {
            $missing[] = 'Bureau of Internal Revenue (BIR) TIN';
        } else {
            $decTin = svDecryptData($row['tin_encrypted']);
            $len = strlen(preg_replace('/\D/', '', $decTin));
            if ($len !== 9 && $len !== 12) {
                $missing[] = 'BIR TIN must be exactly 9 or 12 digits';
            }
        }

        // 4. ID Number & Details Checklist Item
        if (empty(trim($row['id_type'] ?? ''))) $missing[] = 'Government ID Type';
        if (empty($row['id_number_encrypted'])) {
            $missing[] = 'Government ID Number';
        } else {
            $decId = svDecryptData($row['id_number_encrypted']);
            if (strlen($decId) < 4 || strlen($decId) > 30) {
                $missing[] = 'Government ID Number must be between 4 and 30 characters';
            }
        }

        // ID Expiry
        if (empty($row['id_no_expiry'])) {
            $exp = $row['id_expiry_date'] ?? '';
            if (empty($exp) || $exp === '0000-00-00') {
                $missing[] = 'ID Expiry Date (or tick No Expiry)';
            } else {
                $expObj = new DateTime($exp);
                $nowObj = new DateTime('today');
                if ($expObj < $nowObj) {
                    $missing[] = 'Government ID has expired. Please provide a valid ID';
                }
            }
        }

        // 5. Front & Back ID Checklist Items
        if (empty($row['id_front_path'])) $missing[] = 'Front of Government ID document';
        if (empty($row['id_back_path'])) $missing[] = 'Back of Government ID document';

        if (!empty($missing)) {
            jsonError('Cannot submit verification sheet. Missing requirements: ' . implode(', ', $missing), 422, ['missing' => $missing]);
        }

        $subStmt = $pdo->prepare('
            UPDATE supervisor_verifications SET
                status = "submitted",
                submitted_at = NOW(),
                reviewer_remarks = NULL
            WHERE supervisor_user_id = ?
        ');
        $subStmt->execute([$actualUserId]);

        // Notify all active admins that a supervisor submitted their ID for review
        try {
            $supFullName = trim(implode(' ', array_filter([
                trim((string)($row['first_name'] ?? '')),
                trim((string)($row['middle_name'] ?? '')),
                trim((string)($row['last_name'] ?? '')),
                (($row['suffix'] ?? 'None') !== 'None' ? trim((string)$row['suffix']) : '')
            ])));
            if ($supFullName === '') {
                $supFullName = $currentUserRecord['display_name'] ?: $currentUserRecord['username'];
            }
            $supCompany = trim((string)($currentUserRecord['company'] ?? '')) ?: 'Partner Enterprise';
            $verificationId = (int)($row['id'] ?? 0);
            $notifTitle = 'Supervisor ID Verification Submitted';
            $notifMsg = "{$supFullName} ({$supCompany}) submitted their Government ID & TIN verification sheet for admin review.";

            $admStmt = $pdo->query("SELECT username FROM users WHERE LOWER(TRIM(role)) = 'admin' AND status = 'active'");
            $admins = $admStmt ? $admStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if (!empty($admins)) {
                foreach ($admins as $adm) {
                    $admUser = trim((string)($adm['username'] ?? ''));
                    if ($admUser !== '') {
                        createNotification($pdo, $admUser, 'admin', 'supervisor_id_submitted', $notifTitle, $notifMsg, $verificationId);
                    }
                }
            } else {
                createNotification($pdo, '', 'admin', 'supervisor_id_submitted', $notifTitle, $notifMsg, $verificationId);
            }
        } catch (Throwable $notifErr) {
            // Non-fatal: submission succeeded even if notification failed
        }

        jsonSuccess([
            'message' => 'Your ID verification sheet has been submitted. An administrator or coordinator will verify it.',
            'status' => 'submitted'
        ]);
        exit;
    }

    // =========================================================================
    // 6. GET (ADMIN/TEACHER): LIST SUBMISSIONS
    // =========================================================================
    if ($method === 'GET' && $action === 'admin_list') {
        if ($actorRole !== 'admin' && $actorRole !== 'teacher') {
            jsonError('Forbidden. Administrative access required.', 403);
        }

        $statusFilter = trim($_GET['status'] ?? '');
        $sql = '
            SELECT 
                sv.id,
                sv.supervisor_user_id,
                sv.first_name,
                sv.middle_name,
                sv.last_name,
                sv.suffix,
                sv.date_of_birth,
                sv.sex,
                sv.civil_status,
                sv.citizenship,
                sv.status,
                sv.id_type,
                sv.id_expiry_date,
                sv.id_no_expiry,
                sv.issuing_authority,
                sv.tin_last4,
                sv.id_number_last4,
                sv.id_front_path,
                sv.id_back_path,
                sv.submitted_at,
                sv.reviewed_at,
                sv.reviewer_remarks,
                u.username,
                u.full_name AS display_name,
                u.company_assignment AS company,
                u.email
            FROM supervisor_verifications sv
            JOIN users u ON u.id = sv.supervisor_user_id
        ';
        $params = [];
        if ($statusFilter !== '') {
            $sql .= ' WHERE sv.status = ? ';
            $params[] = $statusFilter;
        }
        $sql .= ' ORDER BY CASE sv.status WHEN "submitted" THEN 1 WHEN "draft" THEN 2 WHEN "returned" THEN 3 ELSE 4 END, sv.submitted_at DESC ';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = array_map(function($r) use ($actorRole) {
            $fullName = trim(($r['first_name'] ?? '') . ' ' . ($r['middle_name'] ?? '') . ' ' . ($r['last_name'] ?? '') . ' ' . ($r['suffix'] !== 'None' ? $r['suffix'] : ''));
            if ($fullName === '') $fullName = $r['display_name'] ?: $r['username'];

            return [
                'id' => (int)$r['id'],
                'supervisor_user_id' => (int)$r['supervisor_user_id'],
                'username' => $r['username'],
                'full_name' => $fullName,
                'company' => $r['company'] ?: 'Partner Enterprise',
                'email' => $r['email'],
                'date_of_birth' => $r['date_of_birth'] ?? '',
                'sex' => $r['sex'] ?? '',
                'civil_status' => $r['civil_status'] ?? '',
                'citizenship' => $r['citizenship'] ?: 'Filipino',
                'status' => $r['status'],
                'id_type' => $r['id_type'] ?: 'Not Specified',
                'id_expiry_date' => $r['id_expiry_date'] ?? '',
                'id_no_expiry' => !empty($r['id_no_expiry']),
                'issuing_authority' => $r['issuing_authority'] ?? '',
                'tin_masked' => svMaskTin(null, $r['tin_last4']),
                'id_number_masked' => svMaskIdNumber(null, $r['id_number_last4']),
                'has_front' => !empty($r['id_front_path']),
                'has_back' => !empty($r['id_back_path']),
                // Front/Back URLs only provided for admin per privacy rule
                'front_url' => ($actorRole === 'admin' && !empty($r['id_front_path'])) ? 'api/supervisor-verification-file.php?file=' . urlencode($r['id_front_path']) . '&type=front' : '',
                'back_url' => ($actorRole === 'admin' && !empty($r['id_back_path'])) ? 'api/supervisor-verification-file.php?file=' . urlencode($r['id_back_path']) . '&type=back' : '',
                'submitted_at' => $r['submitted_at'],
                'reviewed_at' => $r['reviewed_at'],
                'reviewer_remarks' => $r['reviewer_remarks']
            ];
        }, $rows);

        jsonSuccess($out);
        exit;
    }

    // =========================================================================
    // 7. POST: ADMIN/TEACHER REVIEW (APPROVE OR RETURN)
    // =========================================================================
    if ($method === 'POST' && $action === 'review') {
        if ($actorRole !== 'admin' && $actorRole !== 'teacher') {
            jsonError('Forbidden.', 403);
        }

        $input = getJsonInput();
        $id = (int)($input['verification_id'] ?? 0);
        $decision = strtolower(trim($input['decision'] ?? ''));
        $remarks = trim($input['remarks'] ?? '');

        if ($id <= 0 || !in_array($decision, ['verify', 'verified', 'return', 'returned'])) {
            jsonError('Verification ID and valid decision (verify/return) are required.', 400);
        }

        $newStatus = ($decision === 'return' || $decision === 'returned') ? 'returned' : 'verified';
        if ($newStatus === 'returned' && $remarks === '') {
            jsonError('Please provide remarks explaining why the verification is returned.', 400);
        }

        $revStmt = $pdo->prepare('
            UPDATE supervisor_verifications SET
                status = ?,
                reviewer_remarks = ?,
                reviewed_by = ?,
                reviewed_at = NOW()
            WHERE id = ?
        ');
        $revStmt->execute([$newStatus, $remarks, $actualUserId, $id]);

        // Audit Log
        $auditStmt = $pdo->prepare('
            INSERT INTO supervisor_verification_audit_logs (verification_id, actor_user_id, actor_username, actor_role, action, details, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $auditStmt->execute([
            $id,
            $actualUserId,
            $currentUserRecord['username'],
            $actorRole,
            $newStatus === 'verified' ? 'approve_verification' : 'return_verification',
            'Decision: ' . $newStatus . ($remarks ? ' | Remarks: ' . $remarks : ''),
            $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ]);

        // Notify supervisor of verification outcome
        try {
            $supStmt = $pdo->prepare('SELECT u.username FROM supervisor_verifications sv JOIN users u ON u.id = sv.supervisor_user_id WHERE sv.id = ? LIMIT 1');
            $supStmt->execute([$id]);
            $supRow = $supStmt->fetch(PDO::FETCH_ASSOC);
            if ($supRow && !empty($supRow['username'])) {
                $notifType = $newStatus === 'verified' ? 'supervisor_id_verified' : 'supervisor_id_returned';
                $notifTitle = $newStatus === 'verified' ? 'Supervisor ID Verified' : 'Supervisor ID Verification Returned';
                $notifMessage = $newStatus === 'verified'
                    ? 'Your Government ID & TIN verification sheet has been verified and approved by the administrator.'
                    : 'Your Government ID verification sheet was returned for revision. Remarks: ' . $remarks;
                createNotification($pdo, $supRow['username'], 'supervisor', $notifType, $notifTitle, $notifMessage, $id);
            }
        } catch (Throwable $notifErr) {}

        jsonSuccess([
            'message' => 'Supervisor ID verification marked as ' . strtoupper($newStatus) . '.',
            'status' => $newStatus
        ]);
        exit;
    }

    // =========================================================================
    // 8. POST: ADMIN PURGE (DELETE RECORD & ID FILES AFTER IMMERSION PERIOD)
    // =========================================================================
    if ($method === 'POST' && $action === 'purge') {
        if ($actorRole !== 'admin') {
            jsonError('Forbidden. Only administrators can delete verification records.', 403);
        }

        $input = getJsonInput();
        $id = (int)($input['verification_id'] ?? 0);
        if ($id <= 0) {
            jsonError('Valid verification ID required.', 400);
        }

        $fStmt = $pdo->prepare('SELECT id_front_path, id_back_path, supervisor_user_id FROM supervisor_verifications WHERE id = ? LIMIT 1');
        $fStmt->execute([$id]);
        $row = $fStmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $destDir = __DIR__ . '/storage/supervisor_ids';
            if (!empty($row['id_front_path'])) {
                @unlink($destDir . '/' . basename($row['id_front_path']));
            }
            if (!empty($row['id_back_path'])) {
                @unlink($destDir . '/' . basename($row['id_back_path']));
            }

            $delStmt = $pdo->prepare('DELETE FROM supervisor_verifications WHERE id = ?');
            $delStmt->execute([$id]);

            // Audit
            $auditStmt = $pdo->prepare('
                INSERT INTO supervisor_verification_audit_logs (verification_id, actor_user_id, actor_username, actor_role, action, details, ip_address)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ');
            $auditStmt->execute([
                $id,
                $actualUserId,
                $currentUserRecord['username'],
                'admin',
                'purge_verification_data',
                'Purged ID documents and data for supervisor user ID: ' . $row['supervisor_user_id'],
                $_SERVER['REMOTE_ADDR'] ?? 'unknown'
            ]);
        }

        jsonSuccess(['message' => 'Verification documents and record purged successfully.']);
        exit;
    }

    jsonError('Unsupported request action.', 400);

} catch (Throwable $e) {
    // Never expose stack trace or sensitive keys
    jsonError('A system error occurred while processing supervisor verification: ' . $e->getMessage(), 500);
}
