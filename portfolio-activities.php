<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const DEPED_PORTFOLIO_TITLES = [
    1  => 'The Worker',
    2  => 'Barangay Clearance Process',
    3  => 'Police Clearance Process',
    4  => "Mayor's Clearance Process",
    5  => 'Mock Job Interview',
    6  => 'Written Narrative of Industry Profile',
    7  => 'Industry Policy',
    8  => 'Industry Organizational Structure',
    9  => 'Conflict Resolution',
    10 => 'Confidentiality in the Workplace',
    11 => 'Day 1 Journal',
    12 => 'Day 2 Journal',
    13 => 'Day 3 Journal',
    14 => 'Day 4 Journal',
    15 => 'Day 5 Journal',
    16 => 'Day 6 Journal',
    17 => 'Day 7 Journal',
    18 => 'Day 8 Journal',
    19 => 'Day 9 Journal',
    20 => 'Day 10 Journal',
    21 => "Parents' Consent Form",
    22 => 'Collage of Work Immersion Experience',
    23 => 'Collage of Senior High School Experience',
    24 => 'The Best Me'
];

try {
    $pdo = getConnection();

    // Ensure table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portfolio_activities` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `activity_number` int(11) NOT NULL,
            `activity_title` varchar(255) NOT NULL,
            `student_id` int(11) NOT NULL,
            `student_name` varchar(255) NOT NULL,
            `username` varchar(100) DEFAULT NULL,
            `content` longtext DEFAULT NULL,
            `media_urls` longtext DEFAULT NULL,
            `status` varchar(50) NOT NULL DEFAULT 'draft',
            `teacher_remarks` text DEFAULT NULL,
            `reviewed_by` varchar(150) DEFAULT NULL,
            `reviewed_at` datetime DEFAULT NULL,
            `submitted_at` datetime DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_student_activity` (`student_id`, `activity_number`),
            KEY `idx_username` (`username`),
            KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();
    $actor = actorFromRequest(getJsonInput());
    $actorRole = strtolower($sessionUser['role'] ?? $actor['role'] ?? 'guest');
    $actorUsername = trim($sessionUser['username'] ?? $actor['username'] ?? '');
    $actorUserId = (int)($sessionUser['id'] ?? $actor['userId'] ?? 0);

    // Helper: Resolve student profile
    $resolveStudentProfile = function(?string $rawIdentifier = null) use ($pdo, $sessionUser, $actorRole, $actorUsername, $actorUserId): ?array {
        $raw = trim((string)($rawIdentifier ?? ''));
        if ($raw !== '') {
            $cleanNum = preg_replace('/^(st|s)-/i', '', $raw);
            if (ctype_digit($cleanNum) && (int)$cleanNum > 0) {
                $st = $pdo->prepare('SELECT * FROM student_profiles WHERE id = ? OR user_id = ? LIMIT 1');
                $st->execute([(int)$cleanNum, (int)$cleanNum]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) return $row;
            }

            $st = $pdo->prepare('
                SELECT sp.*, u.username as portal_username 
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                WHERE u.username = ? OR sp.email = ? OR sp.full_name = ? OR sp.lrn = ?
                LIMIT 1
            ');
            $st->execute([$raw, $raw, $raw, $raw]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        if ($actorRole === 'student') {
            if ($actorUserId > 0) {
                $st = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? LIMIT 1');
                $st->execute([$actorUserId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) return $row;
            }
            if (!empty($actorUsername)) {
                $st = $pdo->prepare('
                    SELECT sp.* FROM student_profiles sp
                    LEFT JOIN users u ON u.id = sp.user_id
                    WHERE u.username = ? OR sp.email = ? OR sp.email LIKE ?
                    LIMIT 1
                ');
                $st->execute([$actorUsername, $actorUsername, "{$actorUsername}%"]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) return $row;
            }
        }

        return null;
    };

    // Helper: Notify Teacher and Supervisor for a student
    $notifyTeacherAndSupervisor = function(int $studentProfileId, string $studentName, string $type, string $title, string $message, $relatedId = null) use ($pdo) {
        try {
            $spStmt = $pdo->prepare('SELECT teacher_username, company_assignment FROM student_profiles WHERE id = ? LIMIT 1');
            $spStmt->execute([$studentProfileId]);
            $sp = $spStmt->fetch(PDO::FETCH_ASSOC);

            $tUser = trim($sp['teacher_username'] ?? '');
            $comp = trim($sp['company_assignment'] ?? '');

            if (!empty($tUser)) {
                createNotification($pdo, $tUser, 'teacher', $type, $title, $message, $relatedId);
            } else {
                $tList = $pdo->query("SELECT username FROM users WHERE role = 'teacher' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tList as $ft) {
                    createNotification($pdo, $ft, 'teacher', $type, $title, $message, $relatedId);
                }
            }

            $supUsers = [];
            if (!empty($comp)) {
                $sStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (company_assignment = ? OR company_assignment LIKE ?)");
                $sStmt->execute([$comp, "%{$comp}%"]);
                $supUsers = $sStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            if (empty($supUsers)) {
                $supList = $pdo->query("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
                $supUsers = $supList ?: [];
            }
            foreach ($supUsers as $sup) {
                createNotification($pdo, $sup, 'supervisor', $type, $title, $message, $relatedId);
            }
        } catch (Throwable $e) {}
    };

    // ==========================================
    // GET: Fetch student's activities (1-24)
    // ==========================================
    if ($method === 'GET') {
        $rawStudent = $_GET['studentId'] ?? ($_GET['student_id'] ?? ($_GET['username'] ?? ($_GET['studentUsername'] ?? ($_GET['studentName'] ?? ($_GET['student_name'] ?? '')))));
        $studentProfile = $resolveStudentProfile($rawStudent);

        if (!$studentProfile) {
            // If still not found and student role, try fallback to first student profile
            if ($actorRole === 'student') {
                $stFallback = $pdo->query('SELECT * FROM student_profiles LIMIT 1');
                $studentProfile = $stFallback->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$studentProfile) {
            jsonError('Student record not found.', 404);
        }

        $studentId = (int)$studentProfile['id'];
        $studentName = $studentProfile['full_name'];
        $studentUsername = $studentProfile['username'] ?? ($studentProfile['email'] ?? '');

        // Fetch existing records from portfolio_activities
        $actStmt = $pdo->prepare('SELECT * FROM portfolio_activities WHERE student_id = ? OR (username IS NOT NULL AND username != "" AND username = ?) ORDER BY activity_number ASC');
        $actStmt->execute([$studentId, $studentUsername]);
        $rows = $actStmt->fetchAll(PDO::FETCH_ASSOC);

        $savedMap = [];
        foreach ($rows as $r) {
            $savedMap[(int)$r['activity_number']] = $r;
        }

        $allActivities = [];
        $approvedCount = 0;
        $submittedCount = 0;

        for ($i = 1; $i <= 24; $i++) {
            $title = DEPED_PORTFOLIO_TITLES[$i] ?? "Activity {$i}";
            $stage = ($i <= 5) ? 'Pre-Immersion' : (($i <= 20) ? 'Immersion Proper' : 'Post-Immersion');
            $category = ($i <= 5) ? 'pre_immersion' : (($i <= 20) ? 'workplace' : 'post_immersion');

            $dbRec = $savedMap[$i] ?? null;
            $status = $dbRec['status'] ?? 'not_started';

            if ($status === 'approved') {
                $approvedCount++;
            } elseif ($status === 'submitted' || $status === 'reviewed') {
                $submittedCount++;
            }

            $allActivities[] = [
                'activity_number' => $i,
                'activityNumber'  => $i,
                'title'           => $title,
                'activityTitle'   => $title,
                'stage'           => $stage,
                'category'        => $category,
                'status'          => $status,
                'content'         => $dbRec['content'] ?? null,
                'media_urls'      => !empty($dbRec['media_urls']) ? json_decode($dbRec['media_urls'], true) : [],
                'teacher_remarks' => $dbRec['teacher_remarks'] ?? null,
                'teacherRemarks'  => $dbRec['teacher_remarks'] ?? null,
                'reviewed_by'     => $dbRec['reviewed_by'] ?? null,
                'reviewed_at'     => $dbRec['reviewed_at'] ?? null,
                'submitted_at'    => $dbRec['submitted_at'] ?? null,
                'db_record'       => $dbRec
            ];
        }

        jsonSuccess([
            'success'        => true,
            'studentId'      => $studentId,
            'studentName'    => $studentName,
            'username'       => $studentUsername,
            'approvedCount'  => $approvedCount,
            'submittedCount' => $submittedCount,
            'totalCount'     => 24,
            'activities'     => $allActivities
        ]);
    }

    // ==========================================
    // POST / PUT: Review OR Student Submission
    // ==========================================
    if ($method === 'POST' || $method === 'PUT') {
        $input = getJsonInput();

        $action = strtolower(trim($input['action'] ?? ''));
        $isReviewAction = in_array($action, ['review', 'approve', 'return', 'returned', 'approved'], true) 
            || ($actorRole === 'teacher' || $actorRole === 'admin') && (isset($input['teacherRemarks']) || isset($input['teacher_remarks']) || isset($input['status']) && in_array(strtolower($input['status']), ['approved', 'returned']));

        // ----------------------------------------------------
        // Path A: Teacher / Admin Review & Approval
        // ----------------------------------------------------
        if ($isReviewAction) {
            if ($actorRole !== 'teacher' && $actorRole !== 'admin') {
                jsonError('Unauthorized. Only Teachers and Admins can review activities.', 403);
            }

            $rawStudent = $input['studentId'] ?? ($input['student_id'] ?? ($input['studentName'] ?? ($input['student_name'] ?? ($input['username'] ?? ''))));
            $studentProfile = $resolveStudentProfile((string)$rawStudent);

            if (!$studentProfile) {
                jsonError('Student record not found for activity review.', 404);
            }

            $studentId = (int)$studentProfile['id'];
            $studentName = $studentProfile['full_name'];
            $studentUsername = $studentProfile['username'] ?? ($studentProfile['email'] ?? 'student');

            $activityNumber = (int)($input['activityNumber'] ?? ($input['activity_number'] ?? 0));
            if ($activityNumber <= 0 || $activityNumber > 24) {
                jsonError('Valid Activity Number (1-24) is required.', 400);
            }

            $newStatus = ($action === 'return' || $action === 'returned' || strtolower($input['status'] ?? '') === 'returned') ? 'returned' : 'approved';
            $remarks = trim($input['teacherRemarks'] ?? ($input['teacher_remarks'] ?? ($input['remarks'] ?? '')));
            if ($newStatus === 'returned' && empty($remarks)) {
                jsonError('Please provide remarks explaining what needs revision.', 422);
            }

            $teacherName = $input['reviewed_by'] ?? ($sessionUser['displayName'] ?? ($sessionUser['username'] ?? 'Teacher Coordinator'));

            $defaultTitle = DEPED_PORTFOLIO_TITLES[$activityNumber] ?? "DepEd Activity {$activityNumber}";

            $upsert = $pdo->prepare("
                INSERT INTO portfolio_activities (
                    activity_number, activity_title, student_id, student_name, username,
                    content, status, teacher_remarks, reviewed_by, reviewed_at, submitted_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    'Completed activity assignment document.', ?, ?, ?, NOW(), NOW()
                )
                ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    teacher_remarks = VALUES(teacher_remarks),
                    reviewed_by = VALUES(reviewed_by),
                    reviewed_at = NOW()
            ");
            $upsert->execute([
                $activityNumber, $defaultTitle, $studentId, $studentName, $studentUsername,
                $newStatus, $remarks, $teacherName
            ]);

            // If Activity 11 to 20, sync review status to accomplishment_journals
            if ($activityNumber >= 11 && $activityNumber <= 20) {
                $dayNum = $activityNumber - 10;
                try {
                    $pdo->prepare("UPDATE accomplishment_journals SET status = ?, teacher_remarks = ?, updated_at = NOW() WHERE (username = ? OR student_name = ?) AND day_number = ?")
                        ->execute([$newStatus, $remarks, $studentUsername, $studentName, $dayNum]);
                } catch (Throwable $je) {}
            }

            logAudit($pdo, $sessionUser['username'] ?? 'teacher', $sessionUser['id'] ?? null, "{$newStatus} Activity {$activityNumber} for {$studentName}", 'portfolio', $studentId);

            // Notify the student about review outcome
            try {
                $actionWord = ($newStatus === 'approved') ? 'approved' : 'returned for revision';
                createNotification(
                    $pdo,
                    $studentUsername,
                    'student',
                    'portfolio_activity_reviewed',
                    "Activity {$activityNumber} " . ucfirst($newStatus),
                    "Teacher {$teacherName} has {$actionWord} your Activity {$activityNumber} ({$defaultTitle})." . ($remarks ? " Remarks: \"{$remarks}\"" : ""),
                    $activityNumber
                );
            } catch (Throwable $e) {}

            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM portfolio_activities WHERE student_id = ? AND status = 'approved'");
            $cntStmt->execute([$studentId]);
            $approvedCount = (int)$cntStmt->fetchColumn();

            jsonSuccess([
                'success'        => true,
                'message'        => "Activity {$activityNumber} marked as {$newStatus}.",
                'activityNumber' => $activityNumber,
                'status'         => $newStatus,
                'teacherRemarks' => $remarks,
                'reviewedBy'     => $teacherName,
                'reviewedAt'     => date('Y-m-d H:i:s'),
                'approvedCount'  => $approvedCount
            ]);
        }

        // ----------------------------------------------------
        // Path B: Student Activity Submission or Draft Save
        // ----------------------------------------------------
        $rawStudent = $input['username'] ?? ($input['studentId'] ?? ($input['student_id'] ?? null));
        $studentProfile = $resolveStudentProfile($rawStudent ? (string)$rawStudent : null);

        if (!$studentProfile) {
            jsonError('Could not identify student account for activity submission.', 400);
        }

        $studentId = (int)$studentProfile['id'];
        $studentName = $studentProfile['full_name'];
        $studentUsername = $studentProfile['username'] ?? ($studentProfile['email'] ?? $actorUsername);

        $activityNumber = (int)($input['activity_number'] ?? ($input['activityNumber'] ?? 0));
        if ($activityNumber <= 0 || $activityNumber > 24) {
            jsonError('Valid Activity Number (1-24) is required.', 400);
        }

        $activityTitle = trim($input['activity_title'] ?? ($input['activityTitle'] ?? ''));
        if (empty($activityTitle)) {
            $activityTitle = DEPED_PORTFOLIO_TITLES[$activityNumber] ?? "DepEd Activity {$activityNumber}";
        }

        $rawContent = $input['content'] ?? '';
        $content = is_array($rawContent) ? json_encode($rawContent) : (string)$rawContent;

        $rawMedia = $input['media_urls'] ?? ($input['mediaUrls'] ?? []);
        $mediaUrls = is_array($rawMedia) ? json_encode($rawMedia) : (string)$rawMedia;

        $submitStatus = strtolower(trim($input['status'] ?? ($action === 'unsubmit' ? 'unsubmit' : 'submitted')));
        $curActStmt = $pdo->prepare("SELECT id, status FROM portfolio_activities WHERE activity_number = ? AND student_id = ? LIMIT 1");
        $curActStmt->execute([$activityNumber, $studentId]);
        $curActRow = $curActStmt->fetch(PDO::FETCH_ASSOC);
        $curActStatus = strtolower(trim((string)($curActRow['status'] ?? '')));

        if ($action === 'unsubmit' || $action === 'unsubmit_activity' || $submitStatus === 'unsubmit') {
            if (!$curActRow) {
                jsonError('No activity submission found to unsubmit.', 404);
            }
            if ($curActStatus === 'approved') {
                jsonError('This activity has already been approved and cannot be unsubmitted.', 400);
            }
            if (!in_array($curActStatus, ['submitted', 'reviewed'], true)) {
                jsonError('Only submitted activities can be unsubmitted.', 400);
            }
            $pdo->prepare("UPDATE portfolio_activities SET status = 'draft', submitted_at = NULL WHERE id = ?")
                ->execute([(int)$curActRow['id']]);
            jsonSuccess([
                'success' => true,
                'message' => "Activity {$activityNumber} unsubmitted. You can now edit and submit again.",
                'activityNumber' => $activityNumber,
                'status' => 'draft'
            ]);
        }

        if ($curActStatus === 'approved') {
            jsonError('This activity has already been approved and cannot be modified.', 400);
        }
        if (in_array($curActStatus, ['submitted', 'reviewed'], true)) {
            jsonError('This activity is already submitted. Unsubmit it first before making changes.', 400);
        }

        if ($submitStatus !== 'draft' && $submitStatus !== 'submitted') {
            $submitStatus = 'submitted';
        }

        $upsert = $pdo->prepare("
            INSERT INTO portfolio_activities (
                activity_number, activity_title, student_id, student_name, username,
                content, media_urls, status, submitted_at
            ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?, ?, CASE WHEN ? = 'submitted' THEN NOW() ELSE NULL END
            )
            ON DUPLICATE KEY UPDATE
                activity_title = VALUES(activity_title),
                content = VALUES(content),
                media_urls = VALUES(media_urls),
                status = VALUES(status),
                submitted_at = CASE WHEN VALUES(status) = 'submitted' THEN NOW() ELSE submitted_at END
        ");
        $upsert->execute([
            $activityNumber, $activityTitle, $studentId, $studentName, $studentUsername,
            $content, $mediaUrls, $submitStatus, $submitStatus
        ]);

        logAudit(
            $pdo,
            $studentUsername,
            $actorUserId ?: null,
            ($submitStatus === 'submitted' ? 'Submitted' : 'Saved Draft') . " Activity {$activityNumber}",
            'portfolio',
            $studentId
        );

        // When submitted, dispatch real-time notifications to Teacher and Supervisor
        if ($submitStatus === 'submitted') {
            $stageText = ($activityNumber <= 10) ? 'Pre-Immersion' : (($activityNumber <= 20) ? 'Workplace Immersion' : 'Post-Immersion');
            $notifyTeacherAndSupervisor(
                $studentId,
                $studentName,
                'portfolio_activity_submitted',
                "Activity {$activityNumber} Submitted ({$stageText})",
                "{$studentName} has submitted Activity {$activityNumber} ({$activityTitle}) for evaluation.",
                $activityNumber
            );
        }

        jsonSuccess([
            'success'        => true,
            'message'        => ($submitStatus === 'submitted') ? "Activity {$activityNumber} submitted successfully!" : "Activity {$activityNumber} draft saved.",
            'activityNumber' => $activityNumber,
            'status'         => $submitStatus,
            'submittedAt'    => date('Y-m-d H:i:s')
        ]);
    }

    jsonError('Unsupported HTTP method.', 405);

} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
