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
        $stmt = $pdo->query('SELECT * FROM document_types ORDER BY document_name ASC');
        jsonSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $documentName = trim($input['documentName'] ?? '');
        $requiredFor = $input['requiredFor'] ?? [];
        $priority = trim($input['priority'] ?? 'required');
        $allowedFileTypes = $input['allowedFileTypes'] ?? [];

        if ($documentName === '') {
            jsonError('Document name is required.');
        }

        $requiredForValue = is_array($requiredFor) && count($requiredFor) > 0 ? implode(',', $requiredFor) : 'all';
        $allowedFileTypesValue = is_array($allowedFileTypes) && count($allowedFileTypes) > 0 ? implode(',', $allowedFileTypes) : 'pdf,jpg,png';

        $stmt = $pdo->prepare(
            'INSERT INTO document_types (document_name, required_for, priority, allowed_file_types, status)
             VALUES (?, ?, ?, ?, ?)' 
        );
        $stmt->execute([$documentName, $requiredForValue, $priority, $allowedFileTypesValue, 'active']);

        $id = (int) $pdo->lastInsertId();
        logAudit($pdo, $actor['username'], $actor['userId'], 'Create Document Type - ' . $documentName, 'document_type', $id);
        jsonSuccess(['id' => $id]);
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
