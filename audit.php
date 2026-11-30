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

    if ($method === 'GET') {
        $sessionUser = requireAuth(['admin']);
        if (isset($_GET['id'])) {
            $stmt = $pdo->prepare('SELECT * FROM audit_logs WHERE id = ?');
            $stmt->execute([(int) $_GET['id']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Audit log not found.', 404);
            }

            $actor = actorFromRequest([]);
            logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, 'View Audit Log #' . $row['id'], 'audit', (int) $row['id']);

            jsonSuccess(mapAuditRow($row));
        }

        if (!empty($_GET['resourceType']) && !empty($_GET['resourceId'])) {
            $stmt = $pdo->prepare(
                'SELECT * FROM audit_logs WHERE resource_type = ? AND resource_id = ? ORDER BY created_at DESC LIMIT 50'
            );
            $stmt->execute([$_GET['resourceType'], (int) $_GET['resourceId']]);
            $rows = array_map('mapAuditRow', $stmt->fetchAll());
            jsonSuccess($rows);
        }

        $stmt = $pdo->query('SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 100');
        $rows = array_map('mapAuditRow', $stmt->fetchAll());
        jsonSuccess($rows);
    }

    if ($method === 'POST') {
        $sessionUser = requireAuth(['admin', 'teacher', 'supervisor', 'student']);
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $action = trim($input['action'] ?? '');
        $resourceType = trim($input['resourceType'] ?? '') ?: null;
        $resourceId = isset($input['resourceId']) ? (int) $input['resourceId'] : null;
        $status = trim($input['status'] ?? 'success');
        $details = trim($input['details'] ?? '') ?: null;

        if ($action === '') {
            jsonError('Action is required.');
        }
        if (!in_array($status, ['success', 'failed'], true)) {
            jsonError('Invalid status.');
        }

        logAudit($pdo, $actor['username'], $actor['userId'], $action, $resourceType, $resourceId, $status, $details);
        jsonSuccess(['logged' => true]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    jsonError('Database error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
