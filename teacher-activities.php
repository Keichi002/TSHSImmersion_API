<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = getConnection();
    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = requireAuth(['teacher', 'adviser', 'coordinator', 'admin']);
    $actorRole = strtolower($sessionUser['role'] ?? 'teacher');

    $teacherId = (int)($sessionUser['id'] ?? 0);
    $teacherUsername = trim((string)($sessionUser['username'] ?? ''));

    if ($method === 'GET') {
        $includeHidden = isset($_GET['include_hidden']) && ($_GET['include_hidden'] === '1' || $_GET['include_hidden'] === 'true');
        
        $where = [];
        $params = [];
        if (!$includeHidden) {
            $where[] = "ta.status = 'active'";
        }
        if ($actorRole !== 'admin' && ($teacherId > 0 || $teacherUsername !== '')) {
            if ($teacherId > 0) {
                $where[] = "(ta.teacher_id = ? OR (ta.teacher_id = 0 AND ta.teacher_username IS NOT NULL AND LOWER(TRIM(ta.teacher_username)) = LOWER(TRIM(?))))";
                $params[] = $teacherId;
                $params[] = $teacherUsername;
            } else {
                $where[] = "(ta.teacher_username IS NOT NULL AND LOWER(TRIM(ta.teacher_username)) = LOWER(TRIM(?)))";
                $params[] = $teacherUsername;
            }
        } elseif ($actorRole === 'admin') {
            $where[] = "(ta.teacher_id = 0 OR EXISTS (SELECT 1 FROM users u WHERE u.id = ta.teacher_id))";
        }

        $sql = "
            SELECT ta.*, 
                   COUNT(sub.id) as total_submissions,
                   SUM(CASE WHEN sub.status = 'approved' THEN 1 ELSE 0 END) as approved_submissions
            FROM teacher_activities ta
            LEFT JOIN activity_submissions sub ON sub.activity_id = ta.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(' AND ', $where);
        }
        $sql .= " GROUP BY ta.id ORDER BY ta.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

        jsonSuccess([
            'activities' => array_map(function($a) {
                return [
                    'id'                   => (int)$a['id'],
                    'teacherId'            => (int)$a['teacher_id'],
                    'teacherUsername'      => $a['teacher_username'],
                    'title'                => $a['title'],
                    'description'          => $a['description'],
                    'responseType'         => $a['response_type'],
                    'maxWords'             => $a['max_words'] ? (int)$a['max_words'] : null,
                    'answerBoxSize'        => $a['answer_box_size'] ?: 'medium',
                    'allowImages'          => (bool)$a['allow_images'],
                    'imageLimit'           => (int)$a['image_limit'],
                    'dueAt'                => $a['due_at'],
                    'status'               => $a['status'],
                    'requiredForClearance' => (bool)$a['required_for_clearance'],
                    'targetType'           => $a['target_type'] ?? 'all',
                    'targetValue'          => $a['target_value'] ?? '',
                    'totalSubmissions'     => (int)$a['total_submissions'],
                    'approvedSubmissions'  => (int)$a['approved_submissions'],
                    'createdAt'            => $a['created_at'],
                    'updatedAt'            => $a['updated_at']
                ];
            }, $activities)
        ]);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $action = trim($input['action'] ?? 'create');

        if ($action === 'create') {
            $title = trim($input['title'] ?? '');
            $description = trim($input['description'] ?? '');
            $responseType = trim($input['responseType'] ?? ($input['response_type'] ?? 'long_text'));
            $maxWords = !empty($input['maxWords']) ? (int)$input['maxWords'] : (!empty($input['max_words']) ? (int)$input['max_words'] : null);
            $answerBoxSize = trim($input['answerBoxSize'] ?? ($input['answer_box_size'] ?? 'medium'));
            $allowImages = (!empty($input['allowImages']) || !empty($input['allow_images']) || $responseType === 'photo_only') ? 1 : 0;
            $imageLimit = !empty($input['imageLimit']) ? (int)$input['imageLimit'] : (!empty($input['image_limit']) ? (int)$input['image_limit'] : ($allowImages ? 3 : 0));
            if ($allowImages && $imageLimit < 1) {
                $imageLimit = 3;
            }
            $dueAt = !empty($input['dueAt']) ? trim($input['dueAt']) : (!empty($input['due_at']) ? trim($input['due_at']) : null);
            $status = (isset($input['status']) && $input['status'] === 'hidden') ? 'hidden' : 'active';
            $requiredForClearance = !empty($input['requiredForClearance']) || !empty($input['required_for_clearance']) ? 1 : 0;
            $targetType = trim($input['targetType'] ?? ($input['target_type'] ?? 'all'));
            $targetValue = trim($input['targetValue'] ?? ($input['target_value'] ?? ''));

            if (!in_array($targetType, ['all', 'strand', 'section', 'selected_students'], true)) {
                $targetType = 'all';
            }

            if (empty($title)) {
                jsonError('Activity title is required.', 400);
            }

            $stmt = $pdo->prepare("
                INSERT INTO teacher_activities (
                    teacher_id, teacher_username, title, description, response_type, 
                    max_words, answer_box_size, allow_images, image_limit, due_at, 
                    status, required_for_clearance, target_type, target_value, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $teacherId, $teacherUsername, $title, $description, $responseType,
                $maxWords, $answerBoxSize, $allowImages, $imageLimit, $dueAt,
                $status, $requiredForClearance, $targetType, $targetValue
            ]);

            $newId = (int)$pdo->lastInsertId();

            // Notify students based on distribution target
            try {
                $notifQuery = "SELECT DISTINCT username, user_id FROM student_profiles WHERE status = 'active'";
                $notifParams = [];
                if ($targetType === 'strand' && !empty($targetValue)) {
                    $notifQuery .= " AND (track = ? OR strand = ?)";
                    $notifParams = [$targetValue, $targetValue];
                } elseif ($targetType === 'section' && !empty($targetValue)) {
                    $notifQuery .= " AND section = ?";
                    $notifParams = [$targetValue];
                }
                $notifStmt = $pdo->prepare($notifQuery);
                $notifStmt->execute($notifParams);
                foreach ($notifStmt->fetchAll(PDO::FETCH_ASSOC) as $st) {
                    if (!empty($st['username'])) {
                        createNotification($pdo, $st['username'], 'student', 'new_activity', "New Activity Assigned: {$title}", "Your teacher assigned a new work immersion activity: {$title}", $newId);
                    }
                }
            } catch (Throwable $e) {}

            logAudit($pdo, $teacherUsername, $teacherId, "Created Teacher Activity '{$title}' ({$targetType})", 'activity', $newId);

            jsonSuccess([
                'success' => true,
                'message' => 'Custom teacher activity created and distributed successfully.',
                'id' => $newId
            ]);
        }

        if ($action === 'edit' || $action === 'update') {
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                jsonError('Activity ID is required for editing.', 400);
            }

            $title = trim($input['title'] ?? '');
            $description = trim($input['description'] ?? '');
            $responseType = trim($input['responseType'] ?? ($input['response_type'] ?? 'long_text'));
            $maxWords = !empty($input['maxWords']) ? (int)$input['maxWords'] : (!empty($input['max_words']) ? (int)$input['max_words'] : null);
            $answerBoxSize = trim($input['answerBoxSize'] ?? ($input['answer_box_size'] ?? 'medium'));
            $allowImages = (!empty($input['allowImages']) || !empty($input['allow_images']) || $responseType === 'photo_only') ? 1 : 0;
            $imageLimit = !empty($input['imageLimit']) ? (int)$input['imageLimit'] : (!empty($input['image_limit']) ? (int)$input['image_limit'] : ($allowImages ? 3 : 0));
            if ($allowImages && $imageLimit < 1) {
                $imageLimit = 3;
            }
            $dueAt = !empty($input['dueAt']) ? trim($input['dueAt']) : (!empty($input['due_at']) ? trim($input['due_at']) : null);
            $status = (isset($input['status']) && $input['status'] === 'hidden') ? 'hidden' : 'active';
            $requiredForClearance = !empty($input['requiredForClearance']) || !empty($input['required_for_clearance']) ? 1 : 0;
            $targetType = trim($input['targetType'] ?? ($input['target_type'] ?? 'all'));
            $targetValue = trim($input['targetValue'] ?? ($input['target_value'] ?? ''));

            if (!in_array($targetType, ['all', 'strand', 'section', 'selected_students'], true)) {
                $targetType = 'all';
            }

            $stmt = $pdo->prepare("
                UPDATE teacher_activities SET 
                    title = ?, description = ?, response_type = ?, max_words = ?, 
                    answer_box_size = ?, allow_images = ?, image_limit = ?, due_at = ?, 
                    status = ?, required_for_clearance = ?, target_type = ?, target_value = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $title, $description, $responseType, $maxWords,
                $answerBoxSize, $allowImages, $imageLimit, $dueAt,
                $status, $requiredForClearance, $targetType, $targetValue, $id
            ]);

            logAudit($pdo, $teacherUsername, $teacherId, "Updated Teacher Activity #{$id}", 'activity', $id);

            jsonSuccess(['success' => true, 'message' => 'Activity updated successfully.']);
        }

        if ($action === 'toggle_status' || $action === 'update_status') {
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                jsonError('Activity ID is required.', 400);
            }

            if (isset($input['status']) && in_array($input['status'], ['active', 'hidden'], true)) {
                $stmt = $pdo->prepare("UPDATE teacher_activities SET status = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$input['status'], $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE teacher_activities SET status = IF(status = 'active', 'hidden', 'active'), updated_at = NOW() WHERE id = ?");
                $stmt->execute([$id]);
            }

            jsonSuccess(['success' => true, 'message' => 'Activity visibility status toggled.']);
        }

        if ($action === 'delete') {
            $id = (int)($input['id'] ?? (isset($_GET['id']) ? (int)$_GET['id'] : 0));
            if ($id <= 0) {
                jsonError('Activity ID is required.', 400);
            }

            try {
                $pdo->prepare("DELETE FROM activity_attachments WHERE submission_id IN (SELECT id FROM activity_submissions WHERE activity_id = ?)")->execute([$id]);
                $pdo->prepare("DELETE FROM activity_submissions WHERE activity_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM teacher_activities WHERE id = ?")->execute([$id]);
            } catch (Throwable $e) {
                jsonError('Failed to delete activity: ' . $e->getMessage(), 500);
            }

            logAudit($pdo, $teacherUsername, $teacherId, "Deleted Teacher Activity #{$id}", 'activity', $id);

            jsonSuccess(['success' => true, 'message' => 'Activity deleted successfully.']);
        }

        jsonError('Invalid action.', 400);
    }

    if ($method === 'DELETE') {
        $input = getJsonInput();
        $id = (int)($input['id'] ?? (isset($_GET['id']) ? (int)$_GET['id'] : 0));
        if ($id <= 0) {
            jsonError('Activity ID is required.', 400);
        }

        try {
            $pdo->prepare("DELETE FROM activity_attachments WHERE submission_id IN (SELECT id FROM activity_submissions WHERE activity_id = ?)")->execute([$id]);
            $pdo->prepare("DELETE FROM activity_submissions WHERE activity_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM teacher_activities WHERE id = ?")->execute([$id]);
        } catch (Throwable $e) {
            jsonError('Failed to delete activity: ' . $e->getMessage(), 500);
        }

        logAudit($pdo, $teacherUsername, $teacherId, "Deleted Teacher Activity #{$id}", 'activity', $id);

        jsonSuccess(['success' => true, 'message' => 'Activity deleted successfully.']);
    }
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
