<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

applyCorsHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$sessionUser = requireAuth(['admin', 'teacher', 'supervisor', 'student']);
$authRole = strtolower($sessionUser['role'] ?? '');
$authUsername = $sessionUser['username'] ?? '';
$authUserId = (int)($sessionUser['id'] ?? 0);

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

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

    // Role-based authorization:
    // Students can only view/download their own files (across pending, approved, or returned/rejected states)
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

    // Teachers can download files belonging to their assigned students or all if admin
    if ($authRole === 'teacher') {
        $teacherUsername = $file['teacher_username'] ?? '';
        $teacherId = (int)($file['teacher_id'] ?? 0);
        if (!empty($teacherUsername) && $teacherUsername !== $authUsername && $teacherId !== $authUserId) {
            // Check if student belongs to teacher
            $chk = $pdo->prepare('SELECT id FROM student_profiles WHERE (id = ? OR email = ? OR full_name = ?) AND (teacher_id = ? OR teacher_username = ?)');
            $chk->execute([$file['student_id'], $file['user_id'], $file['student_name'], $authUserId, $authUsername]);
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
        if (isset($extMap[$ext])) {
            $mimeType = $extMap[$ext];
        } else {
            $mimeType = 'application/octet-stream';
        }
    }

    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($file['file_name']) . '"');
    header('Content-Length: ' . filesize($resolvedFilePath));
    readfile($resolvedFilePath);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Unable to download file.');
}
