<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

$method = $_SERVER['REQUEST_METHOD'];

try {
    $pdo = getConnection();

    $sessionUser = requireAuth(['student', 'teacher', 'monitor', 'adviser', 'coordinator', 'supervisor', 'admin']);
    $authUsername = trim((string)($sessionUser['username'] ?? ''));
    $authRole = strtolower(trim((string)($sessionUser['role'] ?? '')));

    if ($method === 'GET') {
        $username = $authUsername;
        $role = $authRole;
        $unreadOnly = isset($_GET['unread_only']) && ($_GET['unread_only'] === '1' || $_GET['unread_only'] === 'true');
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 50;

        $conditions = [];
        $params = [];

        if ($username && $role) {
            $conditions[] = "(LOWER(TRIM(username)) = LOWER(TRIM(:username)) OR (LOWER(TRIM(role)) = LOWER(TRIM(:role)) AND (username = '' OR username IS NULL OR LOWER(TRIM(username)) = LOWER(TRIM(:username_alt)))))";
            $params[':username'] = $username;
            $params[':role'] = $role;
            $params[':username_alt'] = $username;
        } elseif ($username) {
            $conditions[] = "LOWER(TRIM(username)) = LOWER(TRIM(:username))";
            $params[':username'] = $username;
        } elseif ($role) {
            $conditions[] = "LOWER(TRIM(role)) = LOWER(TRIM(:role))";
            $params[':role'] = $role;
        }

        if ($unreadOnly) {
            $conditions[] = "is_read = 0";
        }

        if ($role === 'admin') {
            $conditions[] = "NOT (LOWER(TRIM(COALESCE(type, ''))) = 'announcement' AND related_id IN (SELECT id FROM announcements WHERE LOWER(TRIM(COALESCE(author_role, ''))) IN ('teacher', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'adviser', 'monitor', 'coordinator')))";
        }

        if ($role === 'supervisor') {
            $conditions[] = "LOWER(TRIM(COALESCE(type, ''))) NOT IN ('document_submitted', 'student_info_sheet_submitted', 'portfolio_activity_submitted', 'reflection_submitted', 'requirement_submitted', 'file_submitted', 'file_uploaded')";
            $conditions[] = "LOWER(COALESCE(title, '')) NOT LIKE '%information sheet%'";
            $conditions[] = "LOWER(COALESCE(title, '')) NOT LIKE '%document submitted%'";
            $conditions[] = "LOWER(COALESCE(title, '')) NOT LIKE '%submitted%document%'";
            $conditions[] = "LOWER(COALESCE(title, '')) NOT LIKE '%reflection submitted%'";
            $conditions[] = "LOWER(COALESCE(title, '')) NOT LIKE '%portfolio activity%'";
        }

        $whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $stmt = $pdo->prepare("SELECT * FROM notifications {$whereClause} ORDER BY created_at DESC, id DESC LIMIT {$limit}");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $notifications = array_map('mapNotificationRow', $rows);

        $countStmt = $pdo->prepare("SELECT COUNT(*) as unread_count FROM notifications {$whereClause} " . ($unreadOnly ? "" : ($whereClause ? "AND is_read = 0" : "WHERE is_read = 0")));
        $countStmt->execute($params);
        $unreadCount = (int) ($countStmt->fetchColumn() ?: 0);

        echo json_encode([
            'success' => true,
            'data' => $notifications,
            'unreadCount' => $unreadCount
        ]);
        exit;
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $body = getJsonInput();

        $id = $body['id'] ?? ($_GET['id'] ?? null);
        $markAll = !empty($body['markAll']) || !empty($_GET['markAll']) || !empty($_GET['all']) || !empty($body['all']);
        $username = trim((string)($body['username'] ?? ($_GET['username'] ?? $authUsername)));
        $role = strtolower(trim((string)($body['role'] ?? ($_GET['role'] ?? $authRole))));
        $isRead = isset($body['isRead']) ? ($body['isRead'] ? 1 : 0) : 1;

        if ($markAll) {
            if (!$username && !$role) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Username or role is required to mark all notifications as read.']);
                exit;
            }

            if ($username && $role) {
                $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE LOWER(TRIM(username)) = LOWER(TRIM(:username)) OR (LOWER(TRIM(role)) = LOWER(TRIM(:role)) AND (username = '' OR username IS NULL OR LOWER(TRIM(username)) = LOWER(TRIM(:username_alt))))");
                $stmt->execute([':username' => $username, ':role' => $role, ':username_alt' => $username]);
            } elseif ($username) {
                $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE LOWER(TRIM(username)) = LOWER(TRIM(:username))');
                $stmt->execute([':username' => $username]);
            } else {
                $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE LOWER(TRIM(role)) = LOWER(TRIM(:role))');
                $stmt->execute([':role' => $role]);
            }
            $affected = $stmt->rowCount();

            echo json_encode(['success' => true, 'updated' => $affected, 'message' => 'All notifications marked as read.']);
            exit;
        }

        if (!$id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Notification ID or markAll flag is required.']);
            exit;
        }

        $stmt = $pdo->prepare('UPDATE notifications SET is_read = :is_read WHERE id = :id');
        $stmt->execute([':is_read' => $isRead, ':id' => (int)$id]);

        echo json_encode(['success' => true, 'id' => (int)$id, 'isRead' => (bool)$isRead]);
        exit;
    }

    if ($method === 'POST') {
        $body = getJsonInput();
        if (empty($body) && !empty($_POST)) {
            $body = $_POST;
        }

        $username = trim((string)($body['username'] ?? ''));
        $role = $body['role'] ?? null;
        $type = trim((string)($body['type'] ?? 'general'));
        $title = trim((string)($body['title'] ?? 'Notification'));
        $message = trim((string)($body['message'] ?? ''));
        $relatedId = $body['relatedId'] ?? ($body['related_id'] ?? null);

        if ($username === '' || $title === '' || $message === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'username, title, and message are required.']);
            exit;
        }

        $uStmt = $pdo->prepare('SELECT username, role, sub_role FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
        $uStmt->execute([$username]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Target user not found for notification.']);
            exit;
        }
        $canonicalUsername = $targetUser['username'];
        if (!$role) {
            $r = strtolower(trim((string)($targetUser['role'] ?? '')));
            $sr = strtolower(trim((string)($targetUser['sub_role'] ?? '')));
            $role = ($r === 'monitor' || $sr === 'monitor') ? 'monitor' : $r;
        }

        $docNotifTypes = [
            'document_submitted',
            'student_info_sheet_submitted',
            'portfolio_activity_submitted',
            'reflection_submitted',
            'requirement_submitted',
            'file_submitted',
            'file_uploaded',
        ];
        if (strtolower(trim((string)$role)) === 'supervisor' && in_array(strtolower(trim($type)), $docNotifTypes, true)) {
            echo json_encode([
                'success' => true,
                'skipped' => true,
                'message' => 'Supervisors do not receive student document submission notifications.'
            ]);
            exit;
        }

        $newId = createNotification($pdo, $canonicalUsername, $role, $type, $title, $message, $relatedId);
        if ($newId <= 0) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Failed to create notification.']);
            exit;
        }

        echo json_encode([
            'success' => true,
            'id' => $newId,
            'message' => 'Notification created successfully.'
        ]);
        exit;
    }

    if ($method === 'DELETE') {
        $id = $_GET['id'] ?? null;
        $clearAll = isset($_GET['clear_all']) && $_GET['clear_all'] === '1';

        if ($clearAll) {
            $stmt = $pdo->prepare('DELETE FROM notifications WHERE username = :username');
            $stmt->execute([':username' => $authUsername]);
            echo json_encode(['success' => true, 'deleted' => $stmt->rowCount()]);
            exit;
        }

        if ($id) {
            if ($authRole === 'admin') {
                $stmt = $pdo->prepare('DELETE FROM notifications WHERE id = :id');
                $stmt->execute([':id' => (int)$id]);
            } else {
                $stmt = $pdo->prepare('DELETE FROM notifications WHERE id = :id AND username = :username');
                $stmt->execute([':id' => (int)$id, ':username' => $authUsername]);
            }
            echo json_encode(['success' => true, 'deleted' => $stmt->rowCount()]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Notification ID or clear_all is required.']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
