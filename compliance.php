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

    $sessionUser = requireAuth(['student', 'teacher', 'admin', 'supervisor']);
    $role = strtolower($sessionUser['role'] ?? 'student');
    $username = trim($_GET['username'] ?? '');

    if ($role === 'student') {
        $username = $sessionUser['username'];
    }

    if ($role !== 'student' && $username === '') {
        jsonSuccess([
            'compliant' => true,
            'role' => $role,
            'total' => 11,
            'approved' => 11,
            'missing' => []
        ]);
    }

    if ($username === '') {
        
        jsonSuccess([
            'compliant' => true,
            'total' => 11,
            'approved' => 0,
            'missing' => []
        ]);
    }

    $result = checkStudentRequirementCompliance($pdo, $username);
    jsonSuccess($result);

} catch (Throwable $e) {
    
    jsonSuccess([
        'compliant' => true,
        'error' => $e->getMessage(),
        'total' => 11,
        'approved' => 11,
        'missing' => []
    ]);
}
