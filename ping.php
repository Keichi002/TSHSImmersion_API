<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

header('Cache-Control: no-cache, no-store, must-revalidate');
jsonSuccess(['ts' => time(), 'status' => 'ok']);
