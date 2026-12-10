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

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS activity_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            actor_username VARCHAR(100) NOT NULL,
            actor_role VARCHAR(50) NULL,
            event_type VARCHAR(100) NOT NULL,
            title VARCHAR(255) NOT NULL,
            detail TEXT NOT NULL,
            related_id VARCHAR(100) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_actor (actor_username),
            INDEX idx_event_type (event_type),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE IF NOT EXISTS admin_tasks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            detail TEXT NULL,
            due_date VARCHAR(50) NULL,
            created_by VARCHAR(100) NULL,
            is_done TINYINT(1) DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_is_done (is_done),
            INDEX idx_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $currentUser = requireAuth(['admin', 'teacher', 'supervisor']);

    $method = $_SERVER['REQUEST_METHOD'];

    function formatRelativeTimeStr(?string $timestamp): string {
        if (!$timestamp) return 'Recent';
        $time = strtotime($timestamp);
        if (!$time) return 'Recent';
        $diff = time() - $time;
        if ($diff < 60) return 'Just now';
        if ($diff < 3600) return floor($diff / 60) . 'm ago';
        if ($diff < 86400) {
            $h = floor($diff / 3600);
            return $h === 1.0 ? '1 hr ago' : $h . ' hrs ago';
        }
        if ($diff < 172800) return 'Yesterday';
        if ($diff < 604800) return floor($diff / 86400) . 'd ago';
        return date('M d, Y', $time);
    }

    
    
    if ($method === 'GET') {
        $action = trim($_GET['action'] ?? '');

        if ($action === 'tasks') {
            $stmt = $pdo->query('SELECT * FROM admin_tasks ORDER BY is_done ASC, created_at DESC LIMIT 50');
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $data = array_map(function($r) {
                return [
                    'id' => (int)$r['id'],
                    'title' => $r['title'],
                    'detail' => $r['detail'],
                    'dueDate' => $r['due_date'],
                    'createdBy' => $r['created_by'],
                    'isDone' => (bool)$r['is_done'],
                    'createdAt' => $r['created_at']
                ];
            }, $rows);
            jsonSuccess($data);
        }

        
        
        $totalStudents = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();

        $activePlacements = (int)$pdo->query("SELECT COUNT(*) FROM student_profiles WHERE company_assignment IS NOT NULL AND TRIM(company_assignment) != '' AND LOWER(TRIM(company_assignment)) != 'not assigned'")->fetchColumn();
        $totalPartners = (int)$pdo->query("SELECT COUNT(*) FROM partners")->fetchColumn();
        $activeMoas = (int)$pdo->query("SELECT COUNT(*) FROM partners WHERE is_active = 1 AND (expiration_date IS NULL OR expiration_date >= CURDATE())")->fetchColumn();

        $pendingTransfers = (int)$pdo->query("SELECT COUNT(*) FROM company_transfers WHERE status = 'pending'")->fetchColumn();
        $pendingDtrs = (int)$pdo->query("SELECT COUNT(*) FROM dtr_records WHERE status IN ('Pending', 'submitted') OR teacher_status = 'pending'")->fetchColumn();
        $pendingFiles = (int)$pdo->query("SELECT COUNT(*) FROM files WHERE status = 'pending'")->fetchColumn();
        $pendingJournals = (int)$pdo->query("SELECT COUNT(*) FROM accomplishment_journals WHERE status = 'pending'")->fetchColumn();
        $expiredMoas = (int)$pdo->query("SELECT COUNT(*) FROM partners WHERE is_active = 1 AND expiration_date IS NOT NULL AND expiration_date < CURDATE()")->fetchColumn();
        $pendingEvals = (int)$pdo->query("SELECT COUNT(*) FROM evaluations WHERE (status != 'completed' AND status != 'evaluated-sealed') OR final_grade = 0")->fetchColumn();

        $itemsNeedingAttention = $pendingTransfers + $pendingDtrs + $pendingFiles + $pendingJournals + $expiredMoas;

        

        ensureDtrEarlyLeaveColumns($pdo);
        $hoursQuery = $pdo->query("
            SELECT id, status, shift_date, time_in, time_out, total_duration, hours_rendered,
                   teacher_status, early_leave, early_leave_reason, remarks
            FROM dtr_records
            WHERE LOWER(TRIM(COALESCE(status, ''))) != 'absent'
        ");
        $totalHoursRendered = 0.0;
        if ($hoursQuery) {
            foreach ($hoursQuery->fetchAll(PDO::FETCH_ASSOC) as $hrRow) {
                if (isWeekendAutoAbsentDtrRow($hrRow)) continue;
                $totalHoursRendered += computeEffectiveDtrHours($hrRow);
            }
        }
        $totalHoursRendered = round($totalHoursRendered, 2);
        $expectedTotalHours = $totalStudents * 80;
        $studentProgressPct = min(100, max(0, round(($totalHoursRendered / max(1, $expectedTotalHours)) * 100)));
        if ($studentProgressPct === 0 && $totalHoursRendered > 0) $studentProgressPct = 10;
        if ($totalHoursRendered >= $expectedTotalHours && $totalHoursRendered > 0) $studentProgressPct = 100;

        $loggedRecentDtrs = (int)$pdo->query("SELECT COUNT(*) FROM dtr_records WHERE shift_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
        $uniqueDays = (int)$pdo->query("SELECT COUNT(DISTINCT shift_date) FROM dtr_records WHERE shift_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
        $expectedRecentDtrs = max(1, $totalStudents * max(1, $uniqueDays));
        $attendanceTrackingPct = min(100, max(0, round(($loggedRecentDtrs / $expectedRecentDtrs) * 100)));
        if ($attendanceTrackingPct === 0 && $loggedRecentDtrs > 0) $attendanceTrackingPct = 100;

        $reqDocTypesCount = (int)$pdo->query("SELECT COUNT(*) FROM document_types WHERE status = 'active'")->fetchColumn();
        if ($reqDocTypesCount === 0) $reqDocTypesCount = 7;
        $approvedDocsCount = (int)$pdo->query("SELECT COUNT(DISTINCT user_id, category) FROM files WHERE status = 'approved'")->fetchColumn();
        $totalRequiredDocs = $totalStudents * $reqDocTypesCount;
        $docCompletionPct = min(100, max(0, round(($approvedDocsCount / max(1, $totalRequiredDocs)) * 100)));
        if ($docCompletionPct === 0 && $approvedDocsCount > 0) $docCompletionPct = round(($approvedDocsCount / max(1, $totalStudents)) * 10);

        

        $totalUploadedFiles = (int)$pdo->query("SELECT COUNT(*) FROM files")->fetchColumn();
        $approvedFiles = (int)$pdo->query("SELECT COUNT(*) FROM files WHERE status = 'approved'")->fetchColumn();
        $docSubmissionPct = $totalUploadedFiles > 0 ? round(($approvedFiles / $totalUploadedFiles) * 100) : 100;

        $evaluatedStudents = (int)$pdo->query("SELECT COUNT(DISTINCT student_name) FROM evaluations WHERE status = 'completed' OR final_grade > 0")->fetchColumn();
        $evaluationReadinessPct = min(100, round(($evaluatedStudents / max(1, $totalStudents)) * 100));

        $dtrStatusCounts = $pdo->query("
            SELECT 
                SUM(CASE WHEN LOWER(status) = 'present' OR LOWER(status) = 'approved' OR LOWER(status) = 'completed' THEN 1 ELSE 0 END) as present_cnt,
                SUM(CASE WHEN LOWER(status) = 'late' THEN 1 ELSE 0 END) as late_cnt,
                SUM(CASE WHEN LOWER(status) = 'absent' THEN 1 ELSE 0 END) as absent_cnt,
                COUNT(*) as total_cnt
            FROM dtr_records
        ")->fetch(PDO::FETCH_ASSOC);

        $totalDtrs = (int)($dtrStatusCounts['total_cnt'] ?? 0);
        $presentCnt = (int)($dtrStatusCounts['present_cnt'] ?? 0);
        $lateCnt = (int)($dtrStatusCounts['late_cnt'] ?? 0);
        $absentCnt = (int)($dtrStatusCounts['absent_cnt'] ?? 0);

        $presentPct = $totalDtrs > 0 ? round(($presentCnt / $totalDtrs) * 100) : 100;
        $latePct = $totalDtrs > 0 ? round(($lateCnt / $totalDtrs) * 100) : 0;
        $absentPct = $totalDtrs > 0 ? round(($absentCnt / $totalDtrs) * 100) : 0;

        
        
        $actStmt = $pdo->query('SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT 10');
        $activityRows = $actStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($activityRows)) {
            
            $auditStmt = $pdo->query("
                SELECT username as actor, action as title, details as detail, created_at 
                FROM audit_logs 
                WHERE action NOT LIKE '%Login%' AND action NOT LIKE '%Failed%' 
                ORDER BY created_at DESC LIMIT 5
            ");
            $activityRows = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $activities = array_map(function($r) {
            return [
                'title' => $r['title'],
                'detail' => $r['detail'],
                'time' => formatRelativeTimeStr($r['created_at'])
            ];
        }, $activityRows);

        if (empty($activities)) {
            $activities = [
                ['title' => 'Portal Database Synchronized', 'detail' => 'All immersion tables connected to live MySQL', 'time' => 'Live'],
                ['title' => 'Immersion Monitoring Active', 'detail' => 'Real-time DTR and document tracking online', 'time' => 'Active']
            ];
        }

        
        
        $upcomingTasks = [];

        if ($pendingDtrs > 0) {
            $upcomingTasks[] = [
                'id' => 'comp-dtr',
                'title' => 'Review pending DTR entries',
                'detail' => "{$pendingDtrs} entries awaiting review",
                'type' => 'computed'
            ];
        }
        if ($pendingTransfers > 0) {
            $upcomingTasks[] = [
                'id' => 'comp-transfers',
                'title' => 'Approve host transfer requests',
                'detail' => "{$pendingTransfers} requests awaiting review",
                'type' => 'computed'
            ];
        }
        if ($pendingFiles > 0) {
            $upcomingTasks[] = [
                'id' => 'comp-files',
                'title' => 'Review student document submissions',
                'detail' => "{$pendingFiles} documents awaiting review",
                'type' => 'computed'
            ];
        }
        if ($pendingJournals > 0) {
            $upcomingTasks[] = [
                'id' => 'comp-journals',
                'title' => 'Verify student accomplishment journals',
                'detail' => "{$pendingJournals} journals awaiting verification",
                'type' => 'computed'
            ];
        }

        $taskStmt = $pdo->query('SELECT * FROM admin_tasks WHERE is_done = 0 ORDER BY created_at DESC LIMIT 8');
        $manualTasks = $taskStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($manualTasks as $t) {
            $upcomingTasks[] = [
                'id' => 'task-' . $t['id'],
                'taskId' => (int)$t['id'],
                'title' => $t['title'],
                'detail' => $t['due_date'] ?: ($t['detail'] ?: 'Scheduled'),
                'type' => 'manual',
                'isDone' => false
            ];
        }

        if (empty($upcomingTasks)) {
            $upcomingTasks = [
                ['title' => 'All pending items resolved', 'detail' => 'Zero overdue tasks in queue', 'type' => 'computed']
            ];
        }

        
        
        $annWhere = (strtolower(trim((string)($currentUser['role'] ?? ''))) === 'admin')
            ? " WHERE LOWER(TRIM(COALESCE(author_role, 'admin'))) NOT IN ('teacher', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'adviser', 'monitor', 'coordinator')"
            : '';
        $annStmt = $pdo->query("SELECT title, message as detail, status FROM announcements{$annWhere} ORDER BY created_at DESC LIMIT 4");
        $annRows = $annStmt->fetchAll(PDO::FETCH_ASSOC);
        $announcements = array_map(function($r) {
            return [
                'title' => $r['title'],
                'detail' => $r['detail'],
                'status' => $r['status'] ?: 'Published'
            ];
        }, $annRows);

        
        
        $auditLogsStmt = $pdo->query("SELECT action as title, details as detail, created_at FROM audit_logs ORDER BY created_at DESC LIMIT 4");
        $auditLogsRows = $auditLogsStmt->fetchAll(PDO::FETCH_ASSOC);
        $auditTimeline = array_map(function($r) {
            return [
                'title' => $r['title'],
                'detail' => $r['detail'] ?: 'Logged in system',
                'time' => formatRelativeTimeStr($r['created_at'])
            ];
        }, $auditLogsRows);

        
        
        $response = [
            'hero' => [
                'title' => 'Work Immersion Operations Overview',
                'subtitle' => 'Monitor learner progress, approvals, partner engagement, and system health from one clean executive dashboard.',
                'badge' => 'Executive Dashboard'
            ],
            'summaryCards' => [
                ['icon' => 'students', 'label' => 'Total Students', 'value' => (string)$totalStudents, 'detail' => 'Active immersion learners'],
                ['icon' => 'assigned', 'label' => 'Active Placements', 'value' => (string)$activePlacements, 'detail' => 'Students deployed to partners'],
                ['icon' => 'industries', 'label' => 'Partner Host Companies', 'value' => (string)$totalPartners, 'detail' => 'Registered partner organizations'],
                ['icon' => 'moa', 'label' => 'Active MOAs', 'value' => (string)$activeMoas, 'detail' => 'Currently valid agreements'],
                ['icon' => 'warning', 'label' => 'Items Needing Attention', 'value' => (string)$itemsNeedingAttention, 'detail' => 'Review required']
            ],
            'pendingCards' => [
                ['icon' => 'documents', 'label' => 'Student Documents Waiting', 'value' => (string)$pendingFiles, 'detail' => 'Awaiting approval', 'targetSection' => 'Dashboard'],
                ['icon' => 'clock', 'label' => 'Daily Time In / Time Out Logs', 'value' => (string)$pendingDtrs, 'detail' => 'Pending DTR review', 'targetSection' => 'Dashboard'],
                ['icon' => 'book', 'label' => 'Daily Student Journals', 'value' => (string)$pendingJournals, 'detail' => 'Awaiting teacher verification', 'targetSection' => 'Dashboard'],
                ['icon' => 'moa', 'label' => 'Expired / Inactive MOAs', 'value' => (string)$expiredMoas, 'detail' => 'Follow-up renewal required', 'targetSection' => 'Partner Industries & MOA']
            ],
            'progress' => [
                ['label' => 'Student progress', 'value' => (string)$studentProgressPct, 'color' => '#2563eb'],
                ['label' => 'Attendance tracking', 'value' => (string)$attendanceTrackingPct, 'color' => '#0f766e'],
                ['label' => 'Document completion', 'value' => (string)$docCompletionPct, 'color' => '#8b5cf6']
            ],
            'stats' => [
                ['label' => 'Document Submission Status', 'value' => "{$docSubmissionPct}% on time"],
                ['label' => 'Evaluation Readiness', 'value' => "{$evaluationReadinessPct}% complete"],
                ['label' => 'MOA Coverage', 'value' => "{$activeMoas} active agreements"]
            ],
            'attendance' => [
                'title' => 'Attendance Summary',
                'items' => [
                    ['label' => 'Present', 'value' => "{$presentPct}%"],
                    ['label' => 'Late', 'value' => "{$latePct}%"],
                    ['label' => 'Absent', 'value' => "{$absentPct}%"]
                ]
            ],
            'activity' => $activities,
            'upcomingTasks' => $upcomingTasks,
            'items' => $announcements,
            'timeline' => $auditTimeline
        ];

        jsonSuccess($response);
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();
        $title = trim($input['title'] ?? '');
        $detail = trim($input['detail'] ?? '');
        $dueDate = trim($input['dueDate'] ?? $input['due_date'] ?? 'Today');
        $createdBy = trim($input['createdBy'] ?? 'admin');

        if ($title === '') {
            jsonError('Task title is required.');
        }

        $stmt = $pdo->prepare('INSERT INTO admin_tasks (title, detail, due_date, created_by, is_done) VALUES (?, ?, ?, ?, 0)');
        $stmt->execute([$title, $detail, $dueDate, $createdBy]);
        $id = (int)$pdo->lastInsertId();

        logActivity($pdo, $createdBy, 'admin', 'admin_task_created', 'Admin Task Created', "Created follow-up task: {$title}", $id);

        jsonSuccess(['id' => $id, 'title' => $title, 'dueDate' => $dueDate, 'created' => true]);
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        $input = getJsonInput();
        $id = (int)($input['id'] ?? $_GET['id'] ?? 0);
        $isDone = isset($input['isDone']) ? (int)$input['isDone'] : (isset($input['is_done']) ? (int)$input['is_done'] : 1);

        if ($id <= 0) {
            jsonError('Task ID is required.');
        }

        $stmt = $pdo->prepare('UPDATE admin_tasks SET is_done = ? WHERE id = ?');
        $stmt->execute([$isDone, $id]);

        jsonSuccess(['id' => $id, 'isDone' => (bool)$isDone, 'updated' => true]);
    }

    
    
    if ($method === 'DELETE') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            $input = getJsonInput();
            $id = (int)($input['id'] ?? 0);
        }

        if ($id <= 0) {
            jsonError('Task ID is required.');
        }

        $stmt = $pdo->prepare('DELETE FROM admin_tasks WHERE id = ?');
        $stmt->execute([$id]);

        jsonSuccess(['id' => $id, 'deleted' => true]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
