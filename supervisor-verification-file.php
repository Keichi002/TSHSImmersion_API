<?php
// =========================================================================
// DepEd Work Immersion Portal — Secure Supervisor ID Document Streamer
// =========================================================================
// Protects Government ID files under RA 10173 (Data Privacy Act of 2012).
// Direct access to upload folder is prohibited via .htaccess.
// =========================================================================

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

applyCorsHeaders('GET, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $sessionUser = getCurrentUserSession();
    $role = strtolower($sessionUser['role'] ?? 'guest');

    if ($role === 'guest') {
        http_response_code(401);
        echo 'Unauthorized. Please log in.';
        exit;
    }

    $fileParam = trim($_GET['file'] ?? '');
    $typeParam = trim($_GET['type'] ?? 'front'); // 'front' or 'back'
    $supIdParam = (int)($_GET['supervisor_id'] ?? 0);

    if ($fileParam === '') {
        http_response_code(400);
        echo 'File parameter required.';
        exit;
    }

    // Prevent directory traversal
    $cleanFilename = basename($fileParam);
    $storageDir = realpath(__DIR__ . '/storage/supervisor_ids');
    if (!$storageDir) {
        http_response_code(500);
        echo 'Secure storage directory not configured.';
        exit;
    }

    $filePath = $storageDir . DIRECTORY_SEPARATOR . $cleanFilename;
    if (!file_exists($filePath) || !is_file($filePath)) {
        http_response_code(404);
        echo 'Document not found.';
        exit;
    }

    $pdo = getConnection();

    // Check authorization: must be the supervisor who owns the file, or an admin
    if ($role === 'supervisor') {
        $sessId = (int)($sessionUser['id'] ?? 0);
        $sessUsername = trim($sessionUser['username'] ?? '');

        // Resolve supervisor internal ID
        $sStmt = $pdo->prepare('SELECT id FROM users WHERE id = ? OR username = ? LIMIT 1');
        $sStmt->execute([$sessId, $sessUsername]);
        $uRow = $sStmt->fetch(PDO::FETCH_ASSOC);
        $actualUserId = (int)($uRow['id'] ?? $sessId);

        $chkStmt = $pdo->prepare('SELECT id_front_path,背面: id_back_path FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1');
        // fallback query without pseudo-syntax:
        $chkStmt = $pdo->prepare('SELECT id_front_path, id_back_path FROM supervisor_verifications WHERE supervisor_user_id = ? LIMIT 1');
        $chkStmt->execute([$actualUserId]);
        $vRow = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$vRow || ($vRow['id_front_path'] !== $cleanFilename && $vRow['id_back_path'] !== $cleanFilename)) {
            http_response_code(403);
            echo 'Access forbidden. You do not own this document.';
            exit;
        }
    } elseif ($role === 'admin') {
        // Log access audit trail
        $auditStmt = $pdo->prepare('
            INSERT INTO supervisor_verification_audit_logs (actor_user_id, actor_username, actor_role, action, details, ip_address)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $auditStmt->execute([
            (int)($sessionUser['id'] ?? 0),
            $sessionUser['username'] ?? 'admin',
            'admin',
            'view_id_document',
            'Viewed document: ' . $cleanFilename . ' (' . $typeParam . ')',
            $ip
        ]);
    } else {
        // Teachers and other roles cannot view full ID documents per privacy specifications
        http_response_code(403);
        echo 'Access forbidden. Only the account owner or system administrators may view ID files.';
        exit;
    }

    // Determine MIME type
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $filePath);
    finfo_close($finfo);

    if (!in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'])) {
        $mime = 'application/octet-stream';
    }

    // Headers
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($filePath));
    header('Content-Disposition: inline; filename="' . $cleanFilename . '"');
    header('Cache-Control: private, no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');

    readfile($filePath);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    echo 'Server error loading document.';
    exit;
}
