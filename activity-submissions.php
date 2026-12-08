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
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    // 1. Check if this is a student request
    $isMyQuery = isset($_GET['my']) && ($_GET['my'] === '1' || $_GET['my'] === 'true');
    $input = ($method === 'POST') ? getJsonInput() : [];
    $isStudentPost = ($method === 'POST') && (isset($input['activity_id']) || isset($input['activityId'])) && !isset($input['submissionId']) && !isset($input['submission_id']);

    if ($actorRole === 'student' || $isMyQuery || $isStudentPost) {
        // Resolve student profile
        $stuUsername = $sessionUser['username'] ?? '';
        $stuId = (int)($sessionUser['studentProfileId'] ?? ($sessionUser['id'] ?? 0));
        if ($stuId <= 0 || empty($stuUsername)) {
            $actor = actorFromRequest($input);
            $stuUsername = $actor['username'] ?: ($stuUsername ?: 'student');
            $stuId = $actor['userId'] ?: $stuId;
        }

        $spCheck = $pdo->prepare('SELECT sp.id, sp.full_name, u.username FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.user_id = ? OR u.username = ? OR sp.email = ? LIMIT 1');
        $spCheck->execute([$sessionUser['id'] ?? 0, $stuUsername, $stuUsername]);
        $spRow = $spCheck->fetch(PDO::FETCH_ASSOC);
        if ($spRow) {
            $stuId = (int)$spRow['id'];
            $stuUsername = $spRow['username'] ?: $stuUsername;
        }

        if ($method === 'GET' && $isMyQuery) {
            $actIdFilter = isset($_GET['activity_id']) ? (int)$_GET['activity_id'] : 0;
            if ($actIdFilter > 0) {
                $subStmt = $pdo->prepare('SELECT * FROM activity_submissions WHERE activity_id = ? AND (student_id = ? OR student_username = ?) LIMIT 1');
                $subStmt->execute([$actIdFilter, $stuId, $stuUsername]);
                $mySub = $subStmt->fetch(PDO::FETCH_ASSOC);
                jsonSuccess($mySub ?: null);
            } else {
                $subStmt = $pdo->prepare('SELECT * FROM activity_submissions WHERE student_id = ? OR student_username = ?');
                $subStmt->execute([$stuId, $stuUsername]);
                $mySubs = $subStmt->fetchAll(PDO::FETCH_ASSOC);
                jsonSuccess($mySubs ?: []);
            }
        }

        if ($method === 'POST' && $isStudentPost) {
            $actId = (int)($input['activity_id'] ?? ($input['activityId'] ?? 0));
            $ansText = $input['answer_text'] ?? ($input['answerText'] ?? '');
            $subAction = strtolower(trim((string)($input['action'] ?? '')));
            $isUnsubmit = ($subAction === 'unsubmit') || !empty($input['unsubmit']);
            $isDraft = !empty($input['draft']);
            $newStatus = $isDraft ? 'draft' : 'submitted';

            if ($actId <= 0) {
                jsonError('Activity ID is required.', 400);
            }

            $curStmt = $pdo->prepare('SELECT id, status FROM activity_submissions WHERE activity_id = ? AND (student_id = ? OR student_username = ?) LIMIT 1');
            $curStmt->execute([$actId, $stuId, $stuUsername]);
            $curRow = $curStmt->fetch(PDO::FETCH_ASSOC);
            $curStatus = strtolower(trim((string)($curRow['status'] ?? '')));

            if ($isUnsubmit) {
                if (!$curRow) {
                    jsonError('No activity submission found to unsubmit.', 404);
                }
                if ($curStatus === 'approved') {
                    jsonError('This activity has already been approved and cannot be unsubmitted.', 400);
                }
                if (!in_array($curStatus, ['submitted', 'reviewed'], true)) {
                    jsonError('Only submitted activities can be unsubmitted.', 400);
                }

                $unSubStmt = $pdo->prepare("UPDATE activity_submissions SET status = 'draft', submitted_at = NULL, updated_at = NOW() WHERE id = ?");
                $unSubStmt->execute([(int)$curRow['id']]);

                logAudit($pdo, $stuUsername, $sessionUser['id'] ?? null, "unsubmitted Activity #{$actId}", 'activity_submission', $actId);

                jsonSuccess([
                    'success' => true,
                    'message' => 'Activity unsubmitted. You can now edit and submit again.',
                    'status' => 'draft',
                    'activityId' => $actId
                ]);
            }

            if ($curStatus === 'approved') {
                jsonError('This activity has already been approved and cannot be modified.', 400);
            }
            if (in_array($curStatus, ['submitted', 'reviewed'], true)) {
                jsonError('This activity is already submitted. Unsubmit it first before making changes.', 400);
            }

            // Upsert student activity submission
            $insStmt = $pdo->prepare("
                INSERT INTO activity_submissions (
                    activity_id, student_id, student_username, answer_text, status, submitted_at, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, CASE WHEN ? = 'submitted' THEN NOW() ELSE NULL END, NOW()
                )
                ON DUPLICATE KEY UPDATE 
                    answer_text = VALUES(answer_text),
                    status = VALUES(status),
                    submitted_at = CASE WHEN VALUES(status) = 'submitted' THEN NOW() ELSE submitted_at END,
                    updated_at = NOW()
            ");
            $insStmt->execute([$actId, $stuId, $stuUsername, $ansText, $newStatus, $newStatus]);

            logAudit($pdo, $stuUsername, $sessionUser['id'] ?? null, "{$newStatus} Activity #{$actId}", 'activity_submission', $actId);

            jsonSuccess([
                'success' => true,
                'message' => $isDraft ? 'Activity draft saved successfully!' : 'Activity submitted to teacher successfully!',
                'status' => $newStatus,
                'activityId' => $actId
            ]);
        }
    }

    if ($actorRole !== 'teacher' && $actorRole !== 'admin') {
        $actor = actorFromRequest(getJsonInput());
        if ($actor && in_array(strtolower($actor['role'] ?? ''), ['teacher', 'admin'], true)) {
            $sessionUser = [
                'id' => $actor['userId'] ?: 2,
                'username' => $actor['username'] ?: 'teacher1',
                'displayName' => $actor['username'] ?: 'Teacher',
                'role' => $actor['role']
            ];
            $actorRole = strtolower($actor['role']);
        }
    }

    if ($actorRole !== 'teacher' && $actorRole !== 'admin') {
        jsonError('Unauthorized. Only Teachers and Admins can view or review submissions.', 403);
    }

    if ($method === 'GET') {
        $activityId = isset($_GET['activity_id']) ? (int)$_GET['activity_id'] : 0;
        if ($activityId <= 0) {
            jsonError('Activity ID is required.', 400);
        }

        // Fetch activity info
        $actStmt = $pdo->prepare('SELECT * FROM teacher_activities WHERE id = ? LIMIT 1');
        $actStmt->execute([$activityId]);
        $activity = $actStmt->fetch(PDO::FETCH_ASSOC);
        if (!$activity) {
            jsonError('Activity not found.', 404);
        }

        // Fetch submissions with student profile details
        $stmt = $pdo->prepare("
            SELECT sub.*, 
                   sp.full_name as student_name, sp.lrn, sp.section, sp.strand
            FROM activity_submissions sub
            LEFT JOIN student_profiles sp ON sp.id = sub.student_id
            WHERE sub.activity_id = ?
            ORDER BY sub.submitted_at DESC
        ");
        $stmt->execute([$activityId]);
        $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch attachments for these submissions
        $subIds = array_column($submissions, 'id');
        $attachmentsBySub = [];
        if (!empty($subIds)) {
            $inClause = implode(',', array_map('intval', $subIds));
            $attStmt = $pdo->query("SELECT * FROM activity_attachments WHERE submission_id IN ($inClause)");
            while ($att = $attStmt->fetch(PDO::FETCH_ASSOC)) {
                $attachmentsBySub[(int)$att['submission_id']][] = [
                    'id'           => (int)$att['id'],
                    'filePath'     => $att['file_path'],
                    'originalName' => $att['original_name'],
                    'mimeType'     => $att['mime_type'],
                    'fileSize'     => (int)$att['file_size']
                ];
            }
        }

        jsonSuccess([
            'activity' => [
                'id'                   => (int)$activity['id'],
                'title'                => $activity['title'],
                'description'          => $activity['description'],
                'responseType'         => $activity['response_type'],
                'requiredForClearance' => (bool)$activity['required_for_clearance']
            ],
            'submissions' => array_map(function($s) use ($attachmentsBySub) {
                $id = (int)$s['id'];
                return [
                    'id'              => $id,
                    'activityId'      => (int)$s['activity_id'],
                    'studentId'       => (int)$s['student_id'],
                    'studentName'     => $s['student_name'] ?? $s['student_username'],
                    'username'        => $s['student_username'],
                    'lrn'             => $s['lrn'] ?? 'N/A',
                    'section'         => $s['section'] ?? 'A',
                    'strand'          => $s['strand'] ?? 'TVL-ICT',
                    'answerText'      => $s['answer_text'],
                    'status'          => $s['status'],
                    'submittedAt'     => $s['submitted_at'],
                    'teacherFeedback' => $s['teacher_feedback'],
                    'reviewedAt'      => $s['reviewed_at'],
                    'reviewedBy'      => $s['reviewed_by'],
                    'attachments'     => $attachmentsBySub[$id] ?? []
                ];
            }, $submissions)
        ]);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $submissionId = (int)($input['submissionId'] ?? ($input['submission_id'] ?? 0));
        $action = strtolower(trim($input['action'] ?? ($input['status'] ?? 'approve')));
        $feedback = trim($input['teacherFeedback'] ?? ($input['feedback'] ?? ($input['remarks'] ?? '')));

        if ($submissionId <= 0) {
            jsonError('Submission ID is required.', 400);
        }

        $newStatus = ($action === 'return' || $action === 'returned' || $action === 'needs_revision') ? 'returned' : 'approved';
        $teacherName = $sessionUser['displayName'] ?? ($sessionUser['username'] ?? 'Teacher');

        $stmt = $pdo->prepare("
            UPDATE activity_submissions SET 
                status = ?, teacher_feedback = ?, reviewed_by = ?, reviewed_at = NOW(), updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$newStatus, $feedback, $teacherName, $submissionId]);

        logAudit($pdo, $sessionUser['username'] ?? 'teacher', $sessionUser['id'] ?? null, "{$newStatus} submission #{$submissionId}", 'activity', $submissionId);

        jsonSuccess([
            'success' => true,
            'message' => "Submission marked as {$newStatus}.",
            'status' => $newStatus,
            'feedback' => $feedback,
            'reviewedBy' => $teacherName
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
