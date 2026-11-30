<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const VALID_TRACK_STATUSES = ['active', 'inactive'];

try {
    $pdo = getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        if (isset($_GET['id'])) {
            $stmt = $pdo->prepare('SELECT * FROM tracks WHERE id = ?');
            $stmt->execute([(int) $_GET['id']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Track not found.', 404);
            }

            $actor = actorFromRequest([]);
            logAudit($pdo, $actor['username'], $actor['userId'], 'View Analytics - ' . $row['name'], 'track', (int) $row['id']);

            jsonSuccess(mapTrackRow($row));
        }

        $stmt = $pdo->query('SELECT * FROM tracks ORDER BY name ASC');
        $rows = array_map('mapTrackRow', $stmt->fetchAll());
        jsonSuccess($rows);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $name = formatFormalTitleCase($input['name'] ?? '');
        $description = trim($input['description'] ?? '');
        $trackHead = formatFormalTitleCase($input['trackHead'] ?? '');
        $availableSlots = (int) ($input['availableSlots'] ?? 0);
        $status = trim($input['status'] ?? 'active');

        if ($name === '') {
            jsonError('Track name is required.');
        }
        if (!in_array($status, VALID_TRACK_STATUSES, true)) {
            jsonError('Invalid track status.');
        }

        $check = $pdo->prepare('SELECT id FROM tracks WHERE name = ?');
        $check->execute([$name]);
        if ($check->fetch()) {
            logAudit($pdo, $actor['username'], $actor['userId'], 'Add Track - ' . $name, 'track', null, 'failed', 'Track already exists');
            jsonError('Track already exists.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO tracks (name, description, track_head, available_slots, status)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $name,
            $description !== '' ? $description : null,
            $trackHead !== '' ? $trackHead : null,
            max(0, $availableSlots),
            $status,
        ]);

        $id = (int) $pdo->lastInsertId();
        logAudit($pdo, $actor['username'], $actor['userId'], 'Add Track - ' . $name, 'track', $id);

        $stmt = $pdo->prepare('SELECT * FROM tracks WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapTrackRow($stmt->fetch()));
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
