<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

define('GOV_ID_UPLOAD_DIR',  __DIR__ . '/uploads/gov_ids/');
define('GOV_ID_MAX_BYTES',   5 * 1024 * 1024);          
define('GOV_ID_ALLOWED_EXT', serialize(['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf']));

define('MOA_UPLOAD_DIR',     __DIR__ . '/uploads/moas/');
define('MOA_MAX_BYTES',      10 * 1024 * 1024);
define('MOA_ALLOWED_EXT',    serialize(['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv']));

function mapMoaSubmissionRow(array $row): array
{
    $hasFile = !empty($row['file_path']);
    $fallbackName = $hasFile ? basename((string) $row['file_path']) : null;
    return [
        'id'                 => (int) $row['id'],
        'partnerId'          => (int) $row['partner_id'],
        'companyName'        => $row['company_name'],
        'senderId'           => $row['sender_id'] !== null ? (int) $row['sender_id'] : null,
        'senderUsername'     => $row['sender_username'],
        'senderName'         => $row['sender_name'] ?? $row['sender_username'],
        'senderRole'         => $row['sender_role'],
        'title'              => $row['title'],
        'notes'              => $row['notes'] ?? null,
        'fileName'           => $row['file_name'] ?: $fallbackName,
        'fileType'           => $row['file_type'] ?? null,
        'fileSize'           => isset($row['file_size']) ? (int) $row['file_size'] : 0,
        'fileUrl'            => $hasFile ? ('api/moa.php?action=download&submission_id=' . (int) $row['id']) : null,
        'status'             => $row['status'] ?? 'sent',
        'receivedById'       => $row['received_by_id'] !== null ? (int) $row['received_by_id'] : null,
        'receivedByUsername' => $row['received_by_username'] ?? null,
        'receivedByName'     => $row['received_by_name'] ?? null,
        'receivedAt'         => $row['received_at'] ?? null,
        'supervisorRemarks'  => $row['supervisor_remarks'] ?? null,
        'createdAt'          => $row['created_at'],
        'updatedAt'          => $row['updated_at'],
    ];
}

function handleMoaFileUpload(): ?array
{
    $fileKey = null;
    foreach (['moa_file', 'file', 'contract', 'document'] as $cand) {
        if (!empty($_FILES[$cand]) && $_FILES[$cand]['error'] !== UPLOAD_ERR_NO_FILE) {
            $fileKey = $cand;
            break;
        }
    }
    if ($fileKey === null) {
        return null;
    }

    $file       = $_FILES[$fileKey];
    $allowedExt = unserialize(MOA_ALLOWED_EXT);

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('MOA file upload error (code: ' . $file['error'] . ').');
    }

    if ($file['size'] > MOA_MAX_BYTES) {
        throw new RuntimeException('MOA file exceeds the 10 MB size limit.');
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('Invalid MOA file type. Allowed: ' . implode(', ', $allowedExt) . '.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']) ?: ($file['type'] ?? 'application/octet-stream');
    $allowedMimes = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-office',
        'application/x-ole-storage',
        'application/cdfv2',
        'text/csv',
        'text/plain',
        'application/csv',
        'application/octet-stream',
        'application/zip',
    ];
    if (!in_array(strtolower($mime), $allowedMimes, true)) {
        throw new RuntimeException('Invalid MOA file content type detected.');
    }

    $uploadDir = MOA_UPLOAD_DIR;
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            throw new RuntimeException('Failed to create MOA upload directory.');
        }
    }

    $safeName = 'moa_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $destPath = $uploadDir . $safeName;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException('Failed to save the uploaded MOA file.');
    }

    return [
        'file_name' => basename($file['name']),
        'file_type' => $mime,
        'file_size' => (int) $file['size'],
        'file_path' => $safeName,
    ];
}

function resolveMoaUserRecord(PDO $pdo, array $sessionUser): ?array
{
    $uid = (int) ($sessionUser['id'] ?? 0);
    $uname = trim((string) ($sessionUser['username'] ?? ''));

    if ($uid > 0) {
        $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, status FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    }
    if ($uname !== '' && strtolower($uname) !== 'guest') {
        $stmt = $pdo->prepare('SELECT id, username, full_name, role, sub_role, company_assignment, status FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
        $stmt->execute([$uname]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    }
    if (strtolower(trim((string) ($sessionUser['role'] ?? ''))) === 'admin') {
        return [
            'id' => $uid > 0 ? $uid : 1,
            'username' => ($uname !== '' && strtolower($uname) !== 'guest') ? $uname : 'admin',
            'full_name' => trim((string) ($sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? 'Administrator'))),
            'role' => 'admin',
            'sub_role' => '',
            'company_assignment' => '',
            'status' => 'active',
        ];
    }
    return null;
}

function resolveMonitorAssignedCompanies(PDO $pdo, array $userRow): array
{
    $uid = (int) ($userRow['id'] ?? 0);
    $uname = trim((string) ($userRow['username'] ?? ''));
    $rawCompanies = parseCompanyAssignmentList($userRow['company_assignment'] ?? '');

    try {
        $spStmt = $pdo->prepare("
            SELECT DISTINCT company_assignment
            FROM student_profiles
            WHERE (monitor_id = ? OR (monitor_username IS NOT NULL AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))
              AND company_assignment IS NOT NULL
              AND TRIM(company_assignment) != ''
              AND LOWER(TRIM(company_assignment)) NOT IN ('not assigned', 'unassigned', 'none', 'null')
              AND status = 'active'
        ");
        $spStmt->execute([$uid, $uname]);
        while ($c = $spStmt->fetchColumn()) {
            foreach (parseCompanyAssignmentList($c) as $parsedComp) {
                $rawCompanies[] = $parsedComp;
            }
        }
    } catch (Throwable $e) {}

    try {
        $saStmt = $pdo->prepare("
            SELECT DISTINCT partner_name
            FROM student_assignments
            WHERE (monitor_id = ? OR (monitor_username IS NOT NULL AND LOWER(TRIM(monitor_username)) = LOWER(TRIM(?))))
              AND partner_name IS NOT NULL
              AND TRIM(partner_name) != ''
              AND LOWER(TRIM(partner_name)) NOT IN ('not assigned', 'unassigned', 'none', 'null')
              AND status IN ('assigned', 'active')
        ");
        $saStmt->execute([$uid, $uname]);
        while ($c = $saStmt->fetchColumn()) {
            foreach (parseCompanyAssignmentList($c) as $parsedComp) {
                $rawCompanies[] = $parsedComp;
            }
        }
    } catch (Throwable $e) {}

    $uniqueLower = [];
    foreach ($rawCompanies as $comp) {
        $k = strtolower(trim($comp));
        if ($k !== '' && !isset($uniqueLower[$k])) {
            $uniqueLower[$k] = $comp;
        }
    }

    if (empty($uniqueLower)) {
        return [];
    }

    $partnersStmt = $pdo->query('SELECT * FROM partners WHERE is_active = 1 ORDER BY company_name ASC');
    $allPartners = $partnersStmt->fetchAll(PDO::FETCH_ASSOC);

    $matched = [];
    foreach ($allPartners as $p) {
        $pNorm = strtolower(trim((string) ($p['company_name'] ?? '')));
        if ($pNorm !== '' && isset($uniqueLower[$pNorm])) {
            $matched[] = mapPartnerRow($p);
        }
    }
    return $matched;
}

function mapSignatoryRow(array $row): array
{
    return [
        'id'            => (int) $row['id'],
        'partnerId'     => (int) $row['partner_id'],
        'signatoryName' => $row['signatory_name'],
        'position'      => $row['position']      ?? null,
        'tin'           => $row['tin']           ?? null,
        'address'       => $row['address']       ?? null,
        'govIdType'     => $row['gov_id_type']   ?? null,
        'govIdNumber'   => $row['gov_id_number'] ?? null,
        'govIdImage'    => $row['gov_id_image']  ?? null,
        'govIdImageUrl' => !empty($row['gov_id_image'])
                            ? 'uploads/gov_ids/' . basename($row['gov_id_image'])
                            : null,
        'createdAt'     => $row['created_at'],
        'updatedAt'     => $row['updated_at'],
    ];
}

function handleGovIdUpload(): ?string
{
    if (empty($_FILES['gov_id_image']) || $_FILES['gov_id_image']['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file      = $_FILES['gov_id_image'];
    $allowedExt = unserialize(GOV_ID_ALLOWED_EXT);

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('File upload error (code: ' . $file['error'] . ').');
    }

    if ($file['size'] > GOV_ID_MAX_BYTES) {
        throw new RuntimeException('Government ID image exceeds the 5 MB size limit.');
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('Invalid file type. Allowed: ' . implode(', ', $allowedExt) . '.');
    }

    $finfo        = new finfo(FILEINFO_MIME_TYPE);
    $mime         = $finfo->file($file['tmp_name']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
    if (!in_array($mime, $allowedMimes, true)) {
        throw new RuntimeException('Invalid file content type detected.');
    }

    $uploadDir = GOV_ID_UPLOAD_DIR;
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            throw new RuntimeException('Failed to create upload directory.');
        }
    }

    $safeName = time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $destPath = $uploadDir . $safeName;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException('Failed to save the uploaded file.');
    }

    return $safeName;
}

try {
    $pdo    = getConnection();
    $actor  = requireAuth(['admin', 'teacher', 'monitor', 'adviser', 'coordinator', 'supervisor']);
    $method = $_SERVER['REQUEST_METHOD'];
    $action = trim((string) ($_GET['action'] ?? ''));

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS moa_signatories (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            partner_id      INT          NOT NULL,
            signatory_name  VARCHAR(255) NOT NULL,
            position        VARCHAR(255) DEFAULT NULL,
            tin             VARCHAR(50)  DEFAULT NULL,
            address         TEXT         DEFAULT NULL,
            gov_id_type     VARCHAR(100) DEFAULT NULL,
            gov_id_number   VARCHAR(100) DEFAULT NULL,
            gov_id_image    VARCHAR(500) DEFAULT NULL,
            created_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_partner_id (partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS moa_submissions (
            id                   INT AUTO_INCREMENT PRIMARY KEY,
            partner_id           INT          NOT NULL,
            company_name         VARCHAR(255) NOT NULL,
            sender_id            INT          NULL,
            sender_username      VARCHAR(100) NOT NULL,
            sender_name          VARCHAR(255) DEFAULT NULL,
            sender_role          VARCHAR(50)  NOT NULL,
            title                VARCHAR(255) NOT NULL,
            notes                TEXT         DEFAULT NULL,
            file_name            VARCHAR(255) DEFAULT NULL,
            file_type            VARCHAR(100) DEFAULT NULL,
            file_size            INT UNSIGNED DEFAULT 0,
            file_path            VARCHAR(500) DEFAULT NULL,
            status               ENUM('sent','received') NOT NULL DEFAULT 'sent',
            received_by_id       INT          NULL,
            received_by_username VARCHAR(100) DEFAULT NULL,
            received_by_name     VARCHAR(255) DEFAULT NULL,
            received_at          TIMESTAMP    NULL DEFAULT NULL,
            supervisor_remarks   TEXT         DEFAULT NULL,
            created_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_moa_sub_partner (partner_id),
            INDEX idx_moa_sub_sender (sender_username),
            INDEX idx_moa_sub_company (company_name),
            INDEX idx_moa_sub_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

function resolveMoaDocumentTarget(PDO $pdo, array $userRow, int $subId, int $partnerId): array
{
    $dbRole = strtolower(trim((string) ($userRow['role'] ?? '')));
    $dbSubRole = strtolower(trim((string) ($userRow['sub_role'] ?? '')));
    $isMonitor = ($dbRole === 'monitor' || $dbSubRole === 'monitor');

    $rawPath = '';
    $fileName = '';
    $fileType = '';
    $fileSize = 0;
    $fileUrl = '';

    if ($subId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM moa_submissions WHERE id = ? LIMIT 1');
        $stmt->execute([$subId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['file_path'])) {
            jsonError('MOA document file not found.', 404);
        }

        if ($dbRole === 'supervisor') {
            $supCompany = strtolower(trim((string) ($userRow['company_assignment'] ?? '')));
            if ($supCompany === '' || $supCompany !== strtolower(trim((string) $row['company_name']))) {
                jsonError('Access denied: You can only view MOA files for your assigned company.', 403);
            }
        } elseif ($isMonitor) {
            $assigned = resolveMonitorAssignedCompanies($pdo, $userRow);
            $assignedIds = array_map(fn($p) => (int) $p['id'], $assigned);
            $isSender = ((int) $row['sender_id'] === (int) $userRow['id'])
                || (strtolower(trim((string) $row['sender_username'])) === strtolower(trim((string) $userRow['username'])));
            if (!$isSender && !in_array((int) $row['partner_id'], $assignedIds, true)) {
                jsonError('Access denied: This MOA does not belong to your assigned company.', 403);
            }
        }

        $rawPath = (string) $row['file_path'];
        $fileName = (string) ($row['file_name'] ?: basename($rawPath));
        $fileType = (string) ($row['file_type'] ?? '');
        $fileSize = (int) ($row['file_size'] ?? 0);
        $fileUrl = 'api/moa.php?action=download&submission_id=' . $subId;
    } elseif ($partnerId > 0) {
        $stmt = $pdo->prepare('SELECT id, company_name, moa_file_name, moa_file_type, moa_file_size, moa_file_path FROM partners WHERE id = ? LIMIT 1');
        $stmt->execute([$partnerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['moa_file_path'])) {
            jsonError('MOA document file not found.', 404);
        }

        if ($dbRole === 'supervisor') {
            $supCompany = strtolower(trim((string) ($userRow['company_assignment'] ?? '')));
            if ($supCompany === '' || $supCompany !== strtolower(trim((string) $row['company_name']))) {
                jsonError('Access denied: You can only view MOA files for your assigned company.', 403);
            }
        } elseif ($isMonitor) {
            $assigned = resolveMonitorAssignedCompanies($pdo, $userRow);
            $assignedIds = array_map(fn($p) => (int) $p['id'], $assigned);
            if (!in_array((int) $row['id'], $assignedIds, true)) {
                jsonError('Access denied: This MOA does not belong to your assigned company.', 403);
            }
        }

        $rawPath = (string) $row['moa_file_path'];
        $fileName = (string) ($row['moa_file_name'] ?: basename($rawPath));
        $fileType = (string) ($row['moa_file_type'] ?? '');
        $fileSize = (int) ($row['moa_file_size'] ?? 0);
        $fileUrl = 'api/moa.php?action=download&partner_id=' . $partnerId;
    } else {
        jsonError('Invalid MOA document reference.', 400);
    }

    $fullPath = MOA_UPLOAD_DIR . basename($rawPath);
    if (!is_file($fullPath)) {
        $resolvedFallback = function_exists('resolveStoredUploadPath') ? resolveStoredUploadPath($rawPath) : null;
        if ($resolvedFallback && is_file($resolvedFallback)) {
            $fullPath = $resolvedFallback;
        }
    }
    if (!is_file($fullPath)) {
        jsonError('MOA file is missing on server.', 404);
    }

    return [
        'fullPath' => $fullPath,
        'fileName' => $fileName ?: basename($fullPath),
        'fileType' => $fileType ?: 'application/octet-stream',
        'fileSize' => $fileSize > 0 ? $fileSize : (int) filesize($fullPath),
        'fileUrl'  => $fileUrl,
    ];
}

    if ($method === 'GET' && $action === 'download') {
        $sessionUser = requireAuth(['admin', 'teacher', 'monitor', 'adviser', 'coordinator', 'supervisor']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        if (!$userRow) {
            jsonError('Authenticated user not found.', 401);
        }

        $subId = isset($_GET['submission_id']) ? (int) $_GET['submission_id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        $partnerId = isset($_GET['partner_id']) ? (int) $_GET['partner_id'] : 0;
        $target = resolveMoaDocumentTarget($pdo, $userRow, $subId, $partnerId);

        header('Content-Type: ' . $target['fileType']);
        header('Content-Disposition: inline; filename="' . basename($target['fileName']) . '"');
        header('Content-Length: ' . $target['fileSize']);
        readfile($target['fullPath']);
        exit;
    }

    if ($method === 'GET' && $action === 'preview') {
        $sessionUser = requireAuth(['admin', 'teacher', 'monitor', 'adviser', 'coordinator', 'supervisor']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        if (!$userRow) {
            jsonError('Authenticated user not found.', 401);
        }

        $subId = isset($_GET['submission_id']) ? (int) $_GET['submission_id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        $partnerId = isset($_GET['partner_id']) ? (int) $_GET['partner_id'] : 0;
        $target = resolveMoaDocumentTarget($pdo, $userRow, $subId, $partnerId);

        $fullPath = $target['fullPath'];
        $fileName = $target['fileName'];
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $fileUrl = $target['fileUrl'];
        $row = ['file_type' => $target['fileType'], 'file_size' => $target['fileSize']];

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            jsonSuccess([
                'kind'     => 'image',
                'ext'      => $ext,
                'fileName' => $fileName,
                'fileType' => $row['file_type'] ?? '',
                'fileSize' => (int) ($row['file_size'] ?? filesize($fullPath)),
                'fileUrl'  => $fileUrl
            ]);
        }

        if ($ext === 'pdf') {
            jsonSuccess([
                'kind'     => 'pdf',
                'ext'      => $ext,
                'fileName' => $fileName,
                'fileType' => $row['file_type'] ?? 'application/pdf',
                'fileSize' => (int) ($row['file_size'] ?? filesize($fullPath)),
                'fileUrl'  => $fileUrl
            ]);
        }

        if (in_array($ext, ['xlsx', 'csv', 'xls'], true)) {
            require_once __DIR__ . '/lib/SimpleXlsxReader.php';
            $raw = file_get_contents($fullPath);
            $isZipOrText = ($raw !== false && (substr($raw, 0, 4) === "PK\x03\x04" || $ext === 'csv' || strpos($raw, "\0") === false));
            if ($isZipOrText) {
                $sheets = SimpleXlsxReader::parseAllSheets($fullPath);
                if (!empty($sheets)) {
                    $previewSheets = array_map(function ($s) {
                        $allRows = is_array($s['rows'] ?? null) ? $s['rows'] : [];
                        return [
                            'name'      => (string) ($s['name'] ?? 'Sheet'),
                            'totalRows' => count($allRows),
                            'rows'      => array_slice($allRows, 0, 250)
                        ];
                    }, $sheets);
                    jsonSuccess([
                        'kind'     => 'spreadsheet',
                        'ext'      => $ext,
                        'fileName' => $fileName,
                        'fileUrl'  => $fileUrl,
                        'sheets'   => $previewSheets
                    ]);
                }
            }
            jsonSuccess([
                'kind'     => 'binary_office',
                'ext'      => $ext,
                'fileName' => $fileName,
                'fileUrl'  => $fileUrl,
                'message'  => 'This legacy spreadsheet format cannot be rendered inline. Use Download File to view it in Excel.'
            ]);
        }

        if ($ext === 'docx') {
            require_once __DIR__ . '/lib/SimpleXlsxReader.php';
            $raw = file_get_contents($fullPath);
            $paragraphs = [];
            if ($raw !== false && substr($raw, 0, 4) === "PK\x03\x04") {
                $entries = SimpleXlsxReader::unzip($raw);
                foreach ($entries as $entryName => $entryData) {
                    if (strtolower(ltrim(str_replace('\\', '/', $entryName), '/')) === 'word/document.xml') {
                        $prevErr = libxml_use_internal_errors(true);
                        $dom = new DOMDocument();
                        if (@$dom->loadXML($entryData, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                            $xpath = new DOMXPath($dom);
                            $pNodes = $xpath->query('//*[local-name()="p"]');
                            if ($pNodes) {
                                foreach ($pNodes as $pNode) {
                                    $tNodes = $xpath->query('.//*[local-name()="t"]', $pNode);
                                    $line = '';
                                    if ($tNodes) {
                                        foreach ($tNodes as $tNode) {
                                            $line .= $tNode->textContent;
                                        }
                                    }
                                    $line = trim($line);
                                    if ($line !== '') {
                                        $paragraphs[] = $line;
                                    }
                                }
                            }
                        }
                        libxml_clear_errors();
                        libxml_use_internal_errors($prevErr);
                        break;
                    }
                }
            }
            jsonSuccess([
                'kind'       => 'docx',
                'ext'        => $ext,
                'fileName'   => $fileName,
                'fileUrl'    => $fileUrl,
                'paragraphs' => $paragraphs
            ]);
        }

        jsonSuccess([
            'kind'     => 'binary_office',
            'ext'      => $ext,
            'fileName' => $fileName,
            'fileUrl'  => $fileUrl,
            'message'  => 'Inline preview is unavailable for this document format. Use Download File to open it on your device.'
        ]);
    }

    if ($method === 'GET' && $action === 'submissions') {
        $sessionUser = requireAuth(['admin', 'teacher', 'monitor', 'adviser', 'coordinator', 'supervisor']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        if (!$userRow) {
            jsonError('Authenticated user not found.', 401);
        }

        $dbRole = strtolower(trim((string) ($userRow['role'] ?? '')));
        $dbSubRole = strtolower(trim((string) ($userRow['sub_role'] ?? '')));
        $isMonitor = ($dbRole === 'monitor' || $dbSubRole === 'monitor');
        $isSupervisor = ($dbRole === 'supervisor');
        $isTeacher = !$isMonitor && in_array($dbRole, ['teacher', 'adviser', 'coordinator'], true);
        $isScopedMonitorRole = ($isMonitor || $isTeacher);

        reconcileAcknowledgedPartnerMoas($pdo);

        $allPartnersStmt = $pdo->query('SELECT * FROM partners WHERE is_active = 1 ORDER BY company_name ASC');
        $allPartners = array_map('mapPartnerRow', $allPartnersStmt->fetchAll(PDO::FETCH_ASSOC));

        $assignedCompanies = $isScopedMonitorRole ? resolveMonitorAssignedCompanies($pdo, $userRow) : [];
        $availableCompanies = $isScopedMonitorRole ? $assignedCompanies : $allPartners;

        // Attach active supervisors per partner so UI can preview recipients
        $supRows = $pdo->query("SELECT id, username, full_name, company_assignment FROM users WHERE LOWER(TRIM(role)) = 'supervisor' AND LOWER(TRIM(COALESCE(status, 'active'))) = 'active'")->fetchAll(PDO::FETCH_ASSOC);
        $supByCompany = [];
        foreach ($supRows as $sr) {
            $rawComp = trim((string) ($sr['company_assignment'] ?? ''));
            $compNames = [];
            if ($rawComp !== '' && str_starts_with($rawComp, '[')) {
                $decoded = json_decode($rawComp, true);
                if (is_array($decoded)) {
                    $compNames = array_filter(array_map(fn($v) => trim((string)$v), $decoded));
                }
            }
            if (empty($compNames) && $rawComp !== '') {
                $compNames = [$rawComp];
            }
            foreach ($compNames as $cn) {
                $cKey = strtolower(trim($cn));
                if ($cKey !== '') {
                    $supByCompany[$cKey][] = [
                        'id'       => (int) $sr['id'],
                        'username' => $sr['username'],
                        'fullName' => $sr['full_name'],
                    ];
                }
            }
        }
        foreach ($availableCompanies as &$comp) {
            $cKey = strtolower(trim((string) ($comp['companyName'] ?? '')));
            $comp['supervisors'] = $supByCompany[$cKey] ?? [];
        }
        unset($comp);
        if ($isScopedMonitorRole) {
            $assignedCompanies = $availableCompanies;
        } else {
            foreach ($assignedCompanies as &$acomp) {
                $cKey = strtolower(trim((string) ($acomp['companyName'] ?? '')));
                $acomp['supervisors'] = $supByCompany[$cKey] ?? [];
            }
            unset($acomp);
        }

        $submissions = [];
        $sentPartnerIds = [];

        if ($isSupervisor) {
            $supComp = trim((string) ($userRow['company_assignment'] ?? ''));
            if ($supComp !== '') {
                $stmt = $pdo->prepare('
                    SELECT ms.*
                    FROM moa_submissions ms
                    INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                    WHERE LOWER(TRIM(ms.company_name)) = LOWER(TRIM(?))
                      AND (ms.sender_id IS NULL OR EXISTS (SELECT 1 FROM users u WHERE u.id = ms.sender_id))
                    ORDER BY ms.created_at DESC, ms.id DESC
                ');
                $stmt->execute([$supComp]);
                $submissions = array_map('mapMoaSubmissionRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
            }
        } elseif ($isScopedMonitorRole) {
            $curUid = (int) $userRow['id'];
            $sentStmt = $pdo->prepare('
                SELECT DISTINCT ms.partner_id
                FROM moa_submissions ms
                INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                WHERE ms.sender_id = ?
                   OR (ms.sender_id IS NULL AND LOWER(TRIM(ms.sender_username)) = LOWER(TRIM(?)))
            ');
            $sentStmt->execute([$curUid, $userRow['username']]);
            $sentPartnerIds = array_values(array_unique(array_map('intval', $sentStmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));

            $assignedIds = array_map(fn($p) => (int) $p['id'], $assignedCompanies);
            if (!empty($assignedIds)) {
                $ph = implode(',', array_fill(0, count($assignedIds), '?'));
                $stmt = $pdo->prepare("
                    SELECT ms.*
                    FROM moa_submissions ms
                    INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                    WHERE ms.sender_id = ?
                       OR (ms.sender_id IS NULL AND LOWER(TRIM(ms.sender_username)) = LOWER(TRIM(?)))
                       OR (ms.partner_id IN ({$ph}) AND EXISTS (SELECT 1 FROM users u WHERE u.id = ms.sender_id))
                    ORDER BY ms.created_at DESC, ms.id DESC
                ");
                $stmt->execute(array_merge([$curUid, $userRow['username']], $assignedIds));
            } else {
                $stmt = $pdo->prepare('
                    SELECT ms.*
                    FROM moa_submissions ms
                    INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                    WHERE ms.sender_id = ?
                       OR (ms.sender_id IS NULL AND LOWER(TRIM(ms.sender_username)) = LOWER(TRIM(?)))
                    ORDER BY ms.created_at DESC, ms.id DESC
                ');
                $stmt->execute([$curUid, $userRow['username']]);
            }
            $submissions = array_map('mapMoaSubmissionRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
        } else {
            $stmt = $pdo->query('
                SELECT ms.*
                FROM moa_submissions ms
                INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                ORDER BY ms.created_at DESC, ms.id DESC
            ');
            $submissions = array_map('mapMoaSubmissionRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        $assignedIdsList = array_map(fn($p) => (int) $p['id'], $assignedCompanies);
        $sentAssignedCount = count(array_intersect($assignedIdsList, $sentPartnerIds));
        $remainingUnsentCount = max(0, count($assignedIdsList) - $sentAssignedCount);
        $assignedNames = array_values(array_filter(array_map(fn($p) => (string) ($p['companyName'] ?? ''), $assignedCompanies)));
        $firstAssigned = $assignedCompanies[0] ?? null;

        jsonSuccess([
            'submissions'        => $submissions,
            'availableCompanies' => $availableCompanies,
            'assignedCompanies'  => $assignedCompanies,
            'monitorMeta'        => [
                'isMonitor'            => $isMonitor,
                'isTeacher'            => $isTeacher,
                'isScopedToAssigned'   => $isScopedMonitorRole,
                'isSupervisor'         => $isSupervisor,
                'assignedCompany'      => !empty($assignedNames) ? implode(', ', $assignedNames) : null,
                'assignedCompanyNames' => $assignedNames,
                'assignedCount'        => count($assignedCompanies),
                'assignedPartnerId'    => $firstAssigned['id'] ?? null,
                'sentPartnerIds'       => $sentPartnerIds,
                'sentCount'            => $isScopedMonitorRole ? $sentAssignedCount : count($sentPartnerIds),
                'maxAllowed'           => $isScopedMonitorRole ? count($assignedCompanies) : null,
                'canSend'              => $isScopedMonitorRole ? ($remainingUnsentCount > 0) : ($dbRole === 'admin'),
                'canAddPartner'        => ($dbRole === 'admin'),
            ],
        ]);
    }

    if ($method === 'GET') {
        $sessionUser = requireAuth(['admin', 'teacher', 'monitor', 'supervisor']);
        if (isset($_GET['id'])) {
            $id   = (int) $_GET['id'];
            $stmt = $pdo->prepare('SELECT * FROM moa_signatories WHERE id = ?');
            $stmt->execute([$id]);
            $row  = $stmt->fetch();
            if (!$row) {
                jsonError('Signatory not found.', 404);
            }
            jsonSuccess(mapSignatoryRow($row));
        }

        $partnerId = isset($_GET['partner_id']) ? (int) $_GET['partner_id'] : 0;
        if ($partnerId <= 0) {
            jsonError('Provide either ?id=X, ?partner_id=X, or ?action=submissions.');
        }

        $stmt = $pdo->prepare(
            'SELECT * FROM moa_signatories WHERE partner_id = ? ORDER BY signatory_name ASC'
        );
        $stmt->execute([$partnerId]);
        jsonSuccess(array_map('mapSignatoryRow', $stmt->fetchAll()));
    }

    if ($method === 'POST' && $action === 'send_moa') {
        $sessionUser = requireAuth(['admin', 'teacher', 'monitor', 'adviser', 'coordinator']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        if (!$userRow) {
            jsonError('Authenticated user not found.', 401);
        }

        $isMultipart = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data');
        $input       = $isMultipart ? $_POST : getJsonInput();

        $dbRole = strtolower(trim((string) ($userRow['role'] ?? '')));
        $dbSubRole = strtolower(trim((string) ($userRow['sub_role'] ?? '')));
        $isMonitor = ($dbRole === 'monitor' || $dbSubRole === 'monitor');
        $isTeacher = !$isMonitor && in_array($dbRole, ['teacher', 'adviser', 'coordinator'], true);
        $isScopedMonitorRole = ($isMonitor || $isTeacher);

        $partnerId   = (int) ($input['partner_id'] ?? ($input['partnerId'] ?? 0));
        $companyName = trim((string) ($input['company_name'] ?? ($input['companyName'] ?? '')));
        $title       = trim((string) ($input['title'] ?? ''));
        $notes       = trim((string) ($input['notes'] ?? ($input['message'] ?? '')));

        if ($title === '') {
            $title = 'Memorandum of Agreement (MOA)';
        }

        $partner = null;
        if ($partnerId > 0) {
            $pStmt = $pdo->prepare('SELECT * FROM partners WHERE id = ? AND is_active = 1 LIMIT 1');
            $pStmt->execute([$partnerId]);
            $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
        } elseif ($companyName !== '') {
            $pStmt = $pdo->prepare('SELECT * FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) AND is_active = 1 LIMIT 1');
            $pStmt->execute([$companyName]);
            $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$partner) {
            jsonError('Selected partner company was not found or is inactive.', 400);
        }

        $resolvedPartnerId = (int) $partner['id'];
        $resolvedCompany   = (string) $partner['company_name'];

        if ($isScopedMonitorRole) {
            $assignedCompanies = resolveMonitorAssignedCompanies($pdo, $userRow);
            if (empty($assignedCompanies)) {
                jsonError('You do not have any assigned company yet. An administrator must assign a company to your account before you can send an MOA.', 403);
            }

            $isAssignedMatch = false;
            foreach ($assignedCompanies as $ac) {
                if ((int) $ac['id'] === $resolvedPartnerId || strtolower(trim((string) $ac['companyName'])) === strtolower(trim($resolvedCompany))) {
                    $isAssignedMatch = true;
                    break;
                }
            }
            if (!$isAssignedMatch) {
                $allowedList = implode(', ', array_map(fn($ac) => (string) ($ac['companyName'] ?? ''), $assignedCompanies));
                jsonError("You can only send an MOA for your assigned company/companies ({$allowedList}).", 403);
            }

            // Enforce 1 MOA per monitored company per user
            $cntStmt = $pdo->prepare('
                SELECT COUNT(*)
                FROM moa_submissions ms
                INNER JOIN partners p ON p.id = ms.partner_id AND p.is_active = 1
                WHERE (ms.sender_id = ? OR (ms.sender_id IS NULL AND LOWER(TRIM(ms.sender_username)) = LOWER(TRIM(?))))
                  AND ms.partner_id = ?
            ');
            $cntStmt->execute([(int) $userRow['id'], $userRow['username'], $resolvedPartnerId]);
            $existingForCompany = (int) $cntStmt->fetchColumn();
            if ($existingForCompany >= 1) {
                jsonError("You have already sent an MOA for {$resolvedCompany}. Only one MOA is allowed per assigned company.", 409);
            }
        }

        $uploadedFile = handleMoaFileUpload();
        $senderRole   = $isMonitor ? 'monitor' : $dbRole;
        $senderName   = trim((string) ($userRow['full_name'] ?? '')) ?: $userRow['username'];

        $ins = $pdo->prepare("
            INSERT INTO moa_submissions
                (partner_id, company_name, sender_id, sender_username, sender_name, sender_role, title, notes, file_name, file_type, file_size, file_path, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'sent')
        ");
        $ins->execute([
            $resolvedPartnerId,
            $resolvedCompany,
            (int) $userRow['id'],
            $userRow['username'],
            $senderName,
            $senderRole,
            $title,
            $notes !== '' ? $notes : null,
            $uploadedFile['file_name'] ?? null,
            $uploadedFile['file_type'] ?? null,
            $uploadedFile['file_size'] ?? 0,
            $uploadedFile['file_path'] ?? null,
        ]);
        $submissionId = (int) $pdo->lastInsertId();

        // Notify active supervisor(s) on that company
        $notifiedSupervisors = [];
        try {
            $supStmt = $pdo->prepare("SELECT id, username, full_name FROM users WHERE role = 'supervisor' AND status = 'active' AND LOWER(TRIM(company_assignment)) = LOWER(TRIM(?))");
            $supStmt->execute([$resolvedCompany]);
            $supervisors = $supStmt->fetchAll(PDO::FETCH_ASSOC);
            $roleLabel = $isMonitor ? 'Teacher Monitor' : 'Teacher';
            foreach ($supervisors as $sup) {
                $notifId = createNotification(
                    $pdo,
                    $sup['username'],
                    'supervisor',
                    'moa_sent',
                    'New MOA Sent for Your Company',
                    "{$senderName} ({$roleLabel}) sent a Memorandum of Agreement (MOA) for {$resolvedCompany}: \"{$title}\". Open your MOA section to view and receive it.",
                    (string) $submissionId
                );
                if ($notifId > 0) {
                    $notifiedSupervisors[] = $sup['username'];
                }
            }
        } catch (Throwable $e) {}

        logAudit(
            $pdo,
            $userRow['username'],
            (int) $userRow['id'],
            'Send MOA',
            'moa_submission',
            $submissionId,
            'success',
            "Sent MOA '{$title}' to {$resolvedCompany}"
        );
        logActivity(
            $pdo,
            $userRow['username'],
            $senderRole,
            'moa_sent',
            'MOA Sent',
            "Sent MOA \"{$title}\" to {$resolvedCompany}",
            (string) $submissionId
        );

        $getStmt = $pdo->prepare('SELECT * FROM moa_submissions WHERE id = ? LIMIT 1');
        $getStmt->execute([$submissionId]);
        jsonSuccess([
            'submission'          => mapMoaSubmissionRow($getStmt->fetch(PDO::FETCH_ASSOC)),
            'notifiedSupervisors' => $notifiedSupervisors,
        ]);
    }

    if (($method === 'POST' || $method === 'PATCH' || $method === 'PUT') && $action === 'receive_moa') {
        $sessionUser = requireAuth(['supervisor', 'admin']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        if (!$userRow) {
            jsonError('Authenticated user not found.', 401);
        }

        $input = getJsonInput();
        $subId = (int) ($_GET['submission_id'] ?? ($_GET['id'] ?? ($input['submission_id'] ?? ($input['submissionId'] ?? ($input['id'] ?? 0)))));
        if ($subId <= 0) {
            jsonError('Missing or invalid MOA submission ID.', 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM moa_submissions WHERE id = ? LIMIT 1');
        $stmt->execute([$subId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            jsonError('MOA submission not found.', 404);
        }

        $dbRole = strtolower(trim((string) ($userRow['role'] ?? '')));
        if ($dbRole === 'supervisor') {
            $supComp = strtolower(trim((string) ($userRow['company_assignment'] ?? '')));
            if ($supComp === '' || $supComp !== strtolower(trim((string) $existing['company_name']))) {
                jsonError('Unauthorized: You can only receive MOAs sent to your assigned company.', 403);
            }
        }

        $partnerId = (int) ($existing['partner_id'] ?? 0);
        $companyName = (string) ($existing['company_name'] ?? '');

        if ($existing['status'] === 'received') {
            $partnerActivated = activatePartnerOnMoaAcknowledged($pdo, $partnerId, $companyName);
            jsonSuccess([
                'submission'          => mapMoaSubmissionRow($existing),
                'alreadyReceived'     => true,
                'partnerMoaActivated' => $partnerActivated,
            ]);
        }

        $remarks = trim((string) ($input['remarks'] ?? ($input['supervisorRemarks'] ?? ($input['supervisor_remarks'] ?? ''))));
        $receiverName = trim((string) ($userRow['full_name'] ?? '')) ?: $userRow['username'];

        $upd = $pdo->prepare("
            UPDATE moa_submissions
               SET status               = 'received',
                   received_by_id       = ?,
                   received_by_username = ?,
                   received_by_name     = ?,
                   received_at          = NOW(),
                   supervisor_remarks   = ?
             WHERE id = ?
        ");
        $upd->execute([
            (int) $userRow['id'],
            $userRow['username'],
            $receiverName,
            $remarks !== '' ? $remarks : null,
            $subId,
        ]);

        $partnerActivated = activatePartnerOnMoaAcknowledged($pdo, $partnerId, $companyName);

        // Notify the sender (Teacher or Teacher Monitor) that supervisor received the MOA
        $notifiedSender = null;
        try {
            $senderStmt = $pdo->prepare('SELECT id, username, role, sub_role FROM users WHERE id = ? OR LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
            $senderStmt->execute([(int) ($existing['sender_id'] ?? 0), (string) ($existing['sender_username'] ?? '')]);
            $senderUser = $senderStmt->fetch(PDO::FETCH_ASSOC);
            if ($senderUser) {
                $sRole = strtolower(trim((string) ($senderUser['role'] ?? 'teacher')));
                $sSub  = strtolower(trim((string) ($senderUser['sub_role'] ?? '')));
                $notifRole = ($sRole === 'monitor' || $sSub === 'monitor') ? 'monitor' : $sRole;
                $msg = "{$receiverName} ({$existing['company_name']}) received your MOA \"{$existing['title']}\"."
                    . ($remarks !== '' ? " Remarks: {$remarks}" : '');
                $notifId = createNotification(
                    $pdo,
                    $senderUser['username'],
                    $notifRole,
                    'moa_received',
                    'MOA Received by Supervisor',
                    $msg,
                    (string) $subId
                );
                if ($notifId > 0) {
                    $notifiedSender = $senderUser['username'];
                }
            }
        } catch (Throwable $e) {}

        logAudit(
            $pdo,
            $userRow['username'],
            (int) $userRow['id'],
            'Receive MOA',
            'moa_submission',
            $subId,
            'success',
            "Supervisor {$receiverName} received MOA '{$existing['title']}' for {$existing['company_name']}"
        );
        logActivity(
            $pdo,
            $userRow['username'],
            $dbRole,
            'moa_received',
            'MOA Received',
            "Received MOA \"{$existing['title']}\" for {$existing['company_name']}",
            (string) $subId
        );

        $getStmt = $pdo->prepare('SELECT * FROM moa_submissions WHERE id = ? LIMIT 1');
        $getStmt->execute([$subId]);
        jsonSuccess([
            'submission'          => mapMoaSubmissionRow($getStmt->fetch(PDO::FETCH_ASSOC)),
            'notifiedSender'      => $notifiedSender,
            'partnerMoaActivated' => $partnerActivated,
        ]);
    }

    if ($method === 'POST' && $action === 'upload_partner_moa') {
        $sessionUser = requireAuth(['admin']);
        $userRow = resolveMoaUserRecord($pdo, $sessionUser);
        $input = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') ? $_POST : getJsonInput();
        $actor = actorFromRequest($input);

        $partnerId = (int) ($input['partner_id'] ?? ($input['partnerId'] ?? ($_GET['partner_id'] ?? 0)));
        $companyName = trim((string) ($input['company_name'] ?? ($input['companyName'] ?? '')));

        $partner = null;
        if ($partnerId > 0) {
            $pStmt = $pdo->prepare('SELECT * FROM partners WHERE id = ? LIMIT 1');
            $pStmt->execute([$partnerId]);
            $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
        } elseif ($companyName !== '') {
            $pStmt = $pdo->prepare('SELECT * FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
            $pStmt->execute([$companyName]);
            $partner = $pStmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!$partner) {
            jsonError('Partner company not found.', 404);
        }

        $uploadedFile = handleMoaFileUpload();
        if (!$uploadedFile) {
            jsonError('Please attach an MOA contract file (PDF, DOC, DOCX, XLSX, or Image).', 422);
        }

        $oldPath = trim((string) ($partner['moa_file_path'] ?? ''));
        if ($oldPath !== '') {
            $oldFull = MOA_UPLOAD_DIR . basename($oldPath);
            if (is_file($oldFull)) {
                @unlink($oldFull);
            }
        }

        $upd = $pdo->prepare('UPDATE partners SET moa_file_name = ?, moa_file_type = ?, moa_file_size = ?, moa_file_path = ? WHERE id = ?');
        $upd->execute([
            $uploadedFile['file_name'],
            $uploadedFile['file_type'],
            $uploadedFile['file_size'],
            $uploadedFile['file_path'],
            (int) $partner['id'],
        ]);

        logAudit(
            $pdo,
            $userRow['username'] ?? ($actor['username'] ?? 'admin'),
            (int) ($userRow['id'] ?? ($actor['userId'] ?? 1)),
            'Upload Partner MOA Contract',
            'partner',
            (int) $partner['id'],
            'success',
            "Uploaded MOA file '{$uploadedFile['file_name']}' for {$partner['company_name']}"
        );

        $getP = $pdo->prepare('SELECT * FROM partners WHERE id = ? LIMIT 1');
        $getP->execute([(int) $partner['id']]);
        jsonSuccess(['partner' => mapPartnerRow($getP->fetch(PDO::FETCH_ASSOC))]);
    }

    if ($method === 'POST') {
        $sessionUser = requireAuth(['admin', 'teacher']);
        $isMultipart = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data');
        $input       = $isMultipart ? $_POST : getJsonInput();
        $actor       = actorFromRequest($input);

        $partnerId     = (int)  ($input['partner_id']    ?? ($input['partnerId'] ?? 0));
        $signatoryName = trim(   $input['signatory_name'] ?? ($input['signatoryName'] ?? ''));
        $position      = trim(   $input['position']       ?? '');
        $tin           = trim(   $input['tin']            ?? '');
        $address       = trim(   $input['address']        ?? '');
        $govIdType     = trim(   $input['gov_id_type']    ?? ($input['govIdType'] ?? ''));
        $govIdNumber   = trim(   $input['gov_id_number']  ?? ($input['govIdNumber'] ?? ''));

        if ($partnerId <= 0) {
            jsonError('partner_id is required and must be a positive integer.');
        }
        if ($signatoryName === '') {
            jsonError('signatory_name is required.');
        }

        $chk = $pdo->prepare('SELECT id FROM partners WHERE id = ?');
        $chk->execute([$partnerId]);
        if (!$chk->fetch()) {
            jsonError('Referenced partner does not exist.', 400);
        }

        $govIdImageFile = handleGovIdUpload();

        $stmt = $pdo->prepare("
            INSERT INTO moa_signatories
                (partner_id, signatory_name, position, tin, address, gov_id_type, gov_id_number, gov_id_image)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $partnerId,
            $signatoryName,
            $position    !== '' ? $position    : null,
            $tin         !== '' ? $tin         : null,
            $address     !== '' ? $address     : null,
            $govIdType   !== '' ? $govIdType   : null,
            $govIdNumber !== '' ? $govIdNumber : null,
            $govIdImageFile,
        ]);

        $id = (int) $pdo->lastInsertId();
        logAudit(
            $pdo,
            $actor['username'],
            $actor['id'] ?? null,
            'Create MOA Signatory',
            'moa_signatory',
            $id,
            'success',
            "Partner #{$partnerId} — {$signatoryName}"
        );

        $stmt = $pdo->prepare('SELECT * FROM moa_signatories WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapSignatoryRow($stmt->fetch()));
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $sessionUser = requireAuth(['admin', 'teacher']);
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Missing or invalid id parameter.');
        }

        $stmt = $pdo->prepare('SELECT * FROM moa_signatories WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            jsonError('Signatory not found.', 404);
        }

        $isMultipart = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data');
        $input       = $isMultipart ? $_POST : getJsonInput();
        $actor       = actorFromRequest($input);

        $signatoryName = trim($input['signatory_name'] ?? $existing['signatory_name']);
        $position      = trim($input['position']       ?? ($existing['position']     ?? ''));
        $tin           = trim($input['tin']            ?? ($existing['tin']          ?? ''));
        $address       = trim($input['address']        ?? ($existing['address']      ?? ''));
        $govIdType     = trim($input['gov_id_type']    ?? ($existing['gov_id_type']  ?? ''));
        $govIdNumber   = trim($input['gov_id_number']  ?? ($existing['gov_id_number'] ?? ''));

        if ($signatoryName === '') {
            jsonError('signatory_name cannot be empty.');
        }

        $govIdImageFile = $existing['gov_id_image'];
        $newUpload      = handleGovIdUpload();
        if ($newUpload !== null) {
            
            if (!empty($govIdImageFile)) {
                $oldPath = GOV_ID_UPLOAD_DIR . basename($govIdImageFile);
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
            $govIdImageFile = $newUpload;
        }

        $update = $pdo->prepare("
            UPDATE moa_signatories
               SET signatory_name = ?,
                   position       = ?,
                   tin            = ?,
                   address        = ?,
                   gov_id_type    = ?,
                   gov_id_number  = ?,
                   gov_id_image   = ?
             WHERE id = ?
        ");
        $update->execute([
            $signatoryName,
            $position    !== '' ? $position    : null,
            $tin         !== '' ? $tin         : null,
            $address     !== '' ? $address     : null,
            $govIdType   !== '' ? $govIdType   : null,
            $govIdNumber !== '' ? $govIdNumber : null,
            $govIdImageFile,
            $id,
        ]);

        logAudit(
            $pdo,
            $actor['username'],
            $actor['id'] ?? null,
            'Update MOA Signatory',
            'moa_signatory',
            $id,
            'success',
            "Updated: {$signatoryName}"
        );

        $stmt = $pdo->prepare('SELECT * FROM moa_signatories WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapSignatoryRow($stmt->fetch()));
    }

    if ($method === 'DELETE') {
        $sessionUser = requireAuth(['admin']);
        $actor       = ['username' => $sessionUser['username'], 'id' => $sessionUser['id'] ?? null];
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Missing or invalid id parameter.');
        }

        $stmt = $pdo->prepare('SELECT * FROM moa_signatories WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            jsonError('Signatory not found.', 404);
        }

        if (!empty($existing['gov_id_image'])) {
            $imgPath = GOV_ID_UPLOAD_DIR . basename($existing['gov_id_image']);
            if (is_file($imgPath)) {
                @unlink($imgPath);
            }
        }

        $del = $pdo->prepare('DELETE FROM moa_signatories WHERE id = ?');
        $del->execute([$id]);

        logAudit(
            $pdo,
            $actor['username'],
            $actor['id'] ?? null,
            'Delete MOA Signatory',
            'moa_signatory',
            $id,
            'success',
            "Deleted: {$existing['signatory_name']}"
        );

        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);

} catch (RuntimeException $e) {
    jsonError($e->getMessage(), 422);
} catch (PDOException $e) {
    handleDatabaseException($e, 'MOA signatory operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
