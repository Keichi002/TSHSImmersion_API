<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Only students may upload activity attachments
$session = requireAuth(['student']);

$pdo      = getConnection();
$userId   = (int)($session['id'] ?? ($session['userId'] ?? 0));

$studentUsername = trim((string)($session['username'] ?? getAuthenticatedStudentUsername() ?? ''));
if ($studentUsername === '' || strtolower($studentUsername) === 'guest') jsonError('Unauthenticated', 401);

$studentProfileId = null;
if ($userId > 0) {
    $stmt = $pdo->prepare("SELECT id FROM student_profiles WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $studentProfileId = $stmt->fetchColumn();
}
if (!$studentProfileId && !empty($studentUsername)) {
    $stmt = $pdo->prepare("
        SELECT sp.id FROM student_profiles sp
        JOIN users u ON u.id = sp.user_id
        WHERE u.username = ?
        LIMIT 1
    ");
    $stmt->execute([$studentUsername]);
    $studentProfileId = $stmt->fetchColumn();
}
if (!$studentProfileId) jsonError('Student profile not found', 404);
$studentProfileId = (int)$studentProfileId;

// ─── POST (upload) ───────────────────────────────────────────────────────────
if ($method === 'POST') {
    $activityId   = isset($_POST['activity_id'])   ? (int)$_POST['activity_id']   : 0;
    $submissionId = isset($_POST['submission_id']) ? (int)$_POST['submission_id'] : 0;

    if (!$activityId) jsonError('activity_id is required', 400);

    // ── Validate activity exists and ALLOWS images (from DB, not request) ─────
    $stmt = $pdo->prepare("SELECT * FROM teacher_activities WHERE id = ? AND status = 'active'");
    $stmt->execute([$activityId]);
    $activity = $stmt->fetch();
    if (!$activity) jsonError('Activity not found', 404);
    if (empty($activity['allow_images']) && ($activity['response_type'] ?? '') !== 'photo_only') {
        jsonError('Image uploads are disabled for this activity.', 403);
    }

    // ── Validate file ─────────────────────────────────────────────────────────
    if (!isset($_FILES['attachment']) || $_FILES['attachment']['error'] !== UPLOAD_ERR_OK) {
        $errCode = $_FILES['attachment']['error'] ?? -1;
        jsonError('File upload failed (error code ' . $errCode . ')', 400);
    }

    $file    = $_FILES['attachment'];
    $maxSize = 5 * 1024 * 1024; // 5 MB

    if ($file['size'] > $maxSize) jsonError('File exceeds the 5 MB limit.', 400);

    // MIME validation using finfo (not trusted extension)
    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($mimeType, $allowedMimes, true)) {
        jsonError('Invalid file type. Only JPG, PNG, GIF, and WEBP are allowed.', 415);
    }

    // Validate the file extension is consistent with MIME
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $ext    = $extMap[$mimeType];

    // ── Resolve or create submission ──────────────────────────────────────────
    if ($submissionId) {
        // Verify ownership and ensure submission is editable
        $stmt = $pdo->prepare("SELECT id, status FROM activity_submissions WHERE id = ? AND student_id = ? AND activity_id = ?");
        $stmt->execute([$submissionId, $studentProfileId, $activityId]);
        $subRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subRow) jsonError('Submission not found or access denied', 404);
        $subStatus = strtolower(trim((string)($subRow['status'] ?? '')));
        if ($subStatus === 'approved') {
            jsonError('This activity has already been approved and attachments cannot be modified.', 400);
        }
        if (in_array($subStatus, ['submitted', 'reviewed'], true)) {
            jsonError('This activity is already submitted. Unsubmit it first before uploading photos.', 400);
        }
    } else {
        // Find or create a draft submission
        $stmt = $pdo->prepare("SELECT id, status FROM activity_submissions WHERE activity_id = ? AND student_id = ?");
        $stmt->execute([$activityId, $studentProfileId]);
        $existingSubRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existingSubRow) {
            $subStatus = strtolower(trim((string)($existingSubRow['status'] ?? '')));
            if ($subStatus === 'approved') {
                jsonError('This activity has already been approved and attachments cannot be modified.', 400);
            }
            if (in_array($subStatus, ['submitted', 'reviewed'], true)) {
                jsonError('This activity is already submitted. Unsubmit it first before uploading photos.', 400);
            }
            $submissionId = (int)$existingSubRow['id'];
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO activity_submissions (activity_id, student_id, student_username, status)
                VALUES (?, ?, ?, 'draft')
            ");
            $stmt->execute([$activityId, $studentProfileId, $studentUsername]);
            $submissionId = (int)$pdo->lastInsertId();
        }
    }

    // ── Check image limit ────────────────────────────────────────────────────
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM activity_attachments WHERE submission_id = ?");
    $stmt->execute([$submissionId]);
    $currentCount = (int)$stmt->fetchColumn();

    $maxImagesAllowed = max(1, (int)($activity['image_limit'] ?: 3));
    if ($currentCount >= $maxImagesAllowed) {
        jsonError('Image limit of ' . $maxImagesAllowed . ' reached for this activity.', 409);
    }

    // ── Save file ─────────────────────────────────────────────────────────────
    $uploadDir = __DIR__ . '/uploads/activity_attachments/';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            jsonError('Server cannot create uploads directory.', 500);
        }
    }

    $safeFilename = bin2hex(random_bytes(16)) . '.' . $ext;
    $destPath     = $uploadDir . $safeFilename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        jsonError('Failed to move uploaded file.', 500);
    }

    $dbPath = 'uploads/activity_attachments/' . $safeFilename;

    try {
        $stmt = $pdo->prepare("
            INSERT INTO activity_attachments (submission_id, file_path, original_name, mime_type, file_size)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$submissionId, $dbPath, $file['name'], $mimeType, $file['size']]);
        $attachId = (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        // Remove orphan file
        @unlink($destPath);
        handleDatabaseException($e, 'Failed to record attachment');
    }

    jsonSuccess([
        'id'            => $attachId,
        'file_path'     => $dbPath,
        'original_name' => $file['name'],
        'mime_type'     => $mimeType,
        'file_size'     => $file['size'],
        'submission_id' => $submissionId,
    ]);

// ─── DELETE ──────────────────────────────────────────────────────────────────
} elseif ($method === 'DELETE') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if (!$id) jsonError('id is required', 400);

    // Ownership & editability check through submission
    $stmt = $pdo->prepare("
        SELECT a.id, a.file_path, s.status
        FROM activity_attachments a
        JOIN activity_submissions s ON s.id = a.submission_id
        WHERE a.id = ? AND s.student_id = ?
    ");
    $stmt->execute([$id, $studentProfileId]);
    $attachment = $stmt->fetch();
    if (!$attachment) jsonError('Attachment not found or access denied', 404);

    $subStatus = strtolower(trim((string)($attachment['status'] ?? '')));
    if ($subStatus === 'approved') {
        jsonError('This activity has already been approved and attachments cannot be removed.', 400);
    }
    if (in_array($subStatus, ['submitted', 'reviewed'], true)) {
        jsonError('This activity is already submitted. Unsubmit it first before removing photos.', 400);
    }

    // Delete physical file
    $fullPath = resolveStoredUploadPath((string)($attachment['file_path'] ?? '')) ?: (__DIR__ . '/' . ltrim((string)$attachment['file_path'], '/'));
    if (file_exists($fullPath)) @unlink($fullPath);

    $stmt = $pdo->prepare("DELETE FROM activity_attachments WHERE id = ?");
    $stmt->execute([$id]);

    jsonSuccess(['id' => $id, 'deleted' => true]);

} else {
    jsonError('Method not allowed', 405);
}
