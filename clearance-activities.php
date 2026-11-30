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
    $sessionUser = getCurrentUserSession();

    if ($method === 'GET') {
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;

        // Fetch required custom teacher activities
        $tStmt = $pdo->prepare("
            SELECT ta.id, ta.title, ta.description, ta.due_at,
                   sub.status as submission_status, sub.reviewed_at
            FROM teacher_activities ta
            LEFT JOIN activity_submissions sub 
                   ON sub.activity_id = ta.id AND sub.student_id = ?
            WHERE ta.required_for_clearance = 1 AND ta.status = 'active'
            ORDER BY ta.created_at ASC
        ");
        $tStmt->execute([$studentId]);
        $teacherReqs = $tStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch DepEd activities status for this student
        $actStmt = $pdo->prepare("
            SELECT activity_number, activity_title, status, reviewed_at
            FROM portfolio_activities
            WHERE student_id = ?
            ORDER BY activity_number ASC
        ");
        $actStmt->execute([$studentId]);
        $depedSaved = $actStmt->fetchAll(PDO::FETCH_ASSOC);
        $depedMap = [];
        foreach ($depedSaved as $d) {
            $depedMap[(int)$d['activity_number']] = $d;
        }

        $depedList = [];
        $approvedDepedCount = 0;
        for ($i = 1; $i <= 24; $i++) {
            $item = $depedMap[$i] ?? null;
            $status = $item['status'] ?? 'submitted';
            if ($status === 'approved') $approvedDepedCount++;
            $depedList[] = [
                'activityNumber' => $i,
                'title'          => $item['activity_title'] ?? "Activity {$i}",
                'status'         => $status,
                'isApproved'     => ($status === 'approved')
            ];
        }

        $approvedTeacherCount = count(array_filter($teacherReqs, fn($t) => $t['submission_status'] === 'approved'));

        jsonSuccess([
            'depedActivities' => [
                'total'         => 24,
                'approvedCount' => $approvedDepedCount,
                'isComplete'    => ($approvedDepedCount === 24),
                'activities'    => $depedList
            ],
            'teacherActivities' => [
                'total'         => count($teacherReqs),
                'approvedCount' => $approvedTeacherCount,
                'isComplete'    => count($teacherReqs) === 0 || ($approvedTeacherCount >= count($teacherReqs)),
                'activities'    => array_map(function($t) {
                    return [
                        'id'         => (int)$t['id'],
                        'title'      => $t['title'],
                        'status'     => $t['submission_status'] ?? 'not_submitted',
                        'isApproved' => ($t['submission_status'] === 'approved'),
                        'dueAt'      => $t['due_at']
                    ];
                }, $teacherReqs)
            ],
            'isAllActivitiesComplete' => ($approvedDepedCount === 24) && (count($teacherReqs) === 0 || $approvedTeacherCount >= count($teacherReqs))
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
