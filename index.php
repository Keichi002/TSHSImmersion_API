<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

jsonSuccess([
    'service' => 'TSHS Work Immersion Portal API',
    'status'  => 'ok',
    'ts'      => time(),
]);
