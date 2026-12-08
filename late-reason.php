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
        CREATE TABLE IF NOT EXISTS `late_time_in_reasons` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `student_id` int(11) NOT NULL,
            `username` varchar(50) NOT NULL,
            `shift_date` date NOT NULL,
            `minutes_late` int(11) NOT NULL,
            `reason` text NOT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_student_date` (`student_id`, `shift_date`),
            CONSTRAINT `fk_late_reason_student` FOREIGN KEY (`student_id`)
                REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];

    
    
    function resolveStudentProfile(PDO $pdo, ?string $reqUsername, int $reqStudentId): array {
        $sessionUser = getCurrentUserSession();
        $authUsername = ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'student')
            ? ($sessionUser['username'] ?? '')
            : ($reqUsername ?: '');
        $authUserId = ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'student')
            ? (int)($sessionUser['id'] ?? 0)
            : 0;

        $studentId = 0;
        $username = $authUsername;

        if ($authUserId > 0) {
            $stmt = $pdo->prepare("SELECT id, email, full_name FROM student_profiles WHERE user_id = ? LIMIT 1");
            $stmt->execute([$authUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [(int)$row['id'], $username ?: $row['email']];
            }
        }

        if (!empty($username)) {
            $stmt = $pdo->prepare("SELECT id, email, full_name FROM student_profiles WHERE email = ? OR email LIKE ? OR full_name = ? LIMIT 1");
            $stmt->execute([$username, "%{$username}%", $username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [(int)$row['id'], $username];
            }

            $uStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
            $uStmt->execute([$username]);
            $uId = (int)($uStmt->fetchColumn() ?: 0);
            if ($uId > 0) {
                $spStmt = $pdo->prepare("SELECT id FROM student_profiles WHERE user_id = ? LIMIT 1");
                $spStmt->execute([$uId]);
                $spId = (int)($spStmt->fetchColumn() ?: 0);
                if ($spId > 0) {
                    return [$spId, $username];
                }
            }
        }

        if ($reqStudentId > 0) {
            $stmt = $pdo->prepare("SELECT id, email FROM student_profiles WHERE id = ? LIMIT 1");
            $stmt->execute([$reqStudentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [(int)$row['id'], $username ?: $row['email']];
            }
        }

        $fallbackId = (int)($pdo->query("SELECT id FROM student_profiles LIMIT 1")->fetchColumn() ?: 1);
        return [$fallbackId, $username ?: 'student'];
    }

    
    
    if ($method === 'GET') {
        $sessionUser = requireAuth(['student', 'teacher', 'admin', 'supervisor']);
        $callerRole = strtolower($sessionUser['role'] ?? '');

        $clientStudentId = isset($_GET['studentId']) ? (int)$_GET['studentId'] : (isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0);
        $clientUsername = trim($_GET['username'] ?? '');
        $shiftDate = trim($_GET['shiftDate'] ?? ($_GET['shift_date'] ?? ''));
        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
        $teacherUser = trim($_GET['teacher_username'] ?? '');

        if ($callerRole === 'student') {
            $clientUsername = $sessionUser['username'];
            $teacherId = 0;
            $teacherUser = '';
        } elseif ($callerRole === 'teacher' && empty($teacherUser) && empty($teacherId)) {
            $teacherUser = $sessionUser['username'];
        }

        if ($teacherId > 0 || $teacherUser !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser, $sessionUser);
            if ($tCtx['isMonitor']) {
                [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $tCtx);
                $stmt = $pdo->prepare("
                    SELECT ltr.*, sp.full_name as student_name, sp.section, sp.strand
                    FROM late_time_in_reasons ltr
                    INNER JOIN student_profiles sp ON sp.id = ltr.student_id
                    WHERE {$monSql}
                    ORDER BY ltr.shift_date DESC, ltr.created_at DESC
                    LIMIT 100
                ");
                $stmt->execute($monParams);
            } else {
                $stmt = $pdo->prepare("
                    SELECT ltr.*, sp.full_name as student_name, sp.section, sp.strand
                    FROM late_time_in_reasons ltr
                    INNER JOIN student_profiles sp ON sp.id = ltr.student_id
                    WHERE (sp.teacher_id = ? OR sp.teacher_username = ? OR sp.monitor_id = ? OR LOWER(TRIM(COALESCE(sp.monitor_username, ''))) = LOWER(TRIM(?)))
                    ORDER BY ltr.shift_date DESC, ltr.created_at DESC
                    LIMIT 100
                ");
                $stmt->execute([$teacherId, $teacherUser, $teacherId, $teacherUser]);
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            jsonSuccess($rows);
        }

        [$studentId, $username] = resolveStudentProfile($pdo, $clientUsername, $clientStudentId);
        $targetDate = $shiftDate ?: date('Y-m-d');

        $stmt = $pdo->prepare("
            SELECT * FROM late_time_in_reasons 
            WHERE (student_id = ? OR username = ?) AND shift_date = ?
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$studentId, $username, $targetDate]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        jsonSuccess([
            'hasSubmitted' => !empty($record),
            'record' => $record ?: null
        ]);
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();
        $sessionUser = requireAuth(['student', 'teacher', 'admin', 'supervisor']);
        $actorRole = strtolower($sessionUser['role'] ?? '');

        $recordId = isset($input['recordId']) ? (int)$input['recordId'] : (isset($input['record_id']) ? (int)$input['record_id'] : 0);
        $clientStudentId = isset($input['studentId']) ? (int)$input['studentId'] : (isset($input['student_id']) ? (int)$input['student_id'] : 0);
        $clientUsername = trim($input['username'] ?? '');
        if ($actorRole === 'student') {
            $clientUsername = !empty($sessionUser['username']) ? $sessionUser['username'] : $clientUsername;
        } else {
            $clientUsername = !empty($input['username']) ? trim($input['username']) : $clientUsername;
        }
        $shiftDate = trim($input['shiftDate'] ?? ($input['shift_date'] ?? date('Y-m-d')));
        $minutesLate = isset($input['minutesLate']) ? (int)$input['minutesLate'] : (isset($input['minutes_late']) ? (int)$input['minutes_late'] : 0);
        $reason = trim($input['reason'] ?? '');

        if (empty($reason)) {
            jsonError('A written explanation for being late is required.', 422);
        }

        if ($recordId > 0) {
            $dtrQuery = $pdo->prepare("SELECT id, student_id, username, shift_date FROM dtr_records WHERE id = ? LIMIT 1");
            $dtrQuery->execute([$recordId]);
            $dtrRow = $dtrQuery->fetch(PDO::FETCH_ASSOC);
            if ($dtrRow) {
                if (empty($shiftDate) || $shiftDate === date('Y-m-d')) {
                    $shiftDate = $dtrRow['shift_date'];
                }
                if ($clientStudentId <= 0 && !empty($dtrRow['student_id'])) {
                    $clientStudentId = (int)$dtrRow['student_id'];
                }
            }
        }

        [$studentId, $username] = resolveStudentProfile($pdo, $clientUsername, $clientStudentId);

        $stmt = $pdo->prepare("
            INSERT INTO late_time_in_reasons (student_id, username, shift_date, minutes_late, reason, status)
            VALUES (?, ?, ?, ?, ?, 'pending')
            ON DUPLICATE KEY UPDATE reason = VALUES(reason), minutes_late = VALUES(minutes_late), status = 'pending'
        ");
        $stmt->execute([$studentId, $username, $shiftDate, $minutesLate, $reason]);
        $id = (int)$pdo->lastInsertId();

        try {
            if ($recordId > 0) {
                $dtrUpd = $pdo->prepare("UPDATE dtr_records SET late_reason = ? WHERE id = ?");
                $dtrUpd->execute([$reason, $recordId]);
            }
            $dtrUpd2 = $pdo->prepare("UPDATE dtr_records SET late_reason = ? WHERE (student_id = ? OR username = ?) AND shift_date = ?");
            $dtrUpd2->execute([$reason, $studentId, $username, $shiftDate]);
        } catch (Throwable $e) {}

        try {
            $flagUpd = $pdo->prepare("UPDATE flagged_attendance SET reason = CONCAT(reason, ' | Student Explanation: ', ?) WHERE (dtr_record_id = ? OR ((student_id = ? OR username = ?) AND shift_date = ?)) AND reason NOT LIKE ?");
            $flagUpd->execute([$reason, $recordId ?: 0, $studentId, $username, $shiftDate, "%Student Explanation: %"]);
        } catch (Throwable $e) {}

        $spStmt = $pdo->prepare("SELECT full_name, teacher_username FROM student_profiles WHERE id = ? LIMIT 1");
        $spStmt->execute([$studentId]);
        $spRow = $spStmt->fetch(PDO::FETCH_ASSOC);
        $studentFullName = $spRow['full_name'] ?? $username;
        $teacherUser = $spRow['teacher_username'] ?? '';

        if (!empty($teacherUser)) {
            createNotification(
                $pdo,
                $teacherUser,
                'teacher',
                'late_reason_submitted',
                'Late Time-In Explanation Submitted',
                "Student {$studentFullName} submitted an explanation for {$minutesLate} minutes late on {$shiftDate}: \"{$reason}\"",
                $id
            );
        }

        logAudit($pdo, $username, $studentId, 'LATE_REASON_SUBMITTED', 'attendance', $id ?: null, 'success', "Student submitted late time-in reason ({$minutesLate}m late): {$reason}");

        jsonSuccess([
            'id' => $id,
            'studentId' => $studentId,
            'username' => $username,
            'shiftDate' => $shiftDate,
            'minutesLate' => $minutesLate,
            'reason' => $reason,
            'status' => 'pending',
            'message' => 'Late reason recorded and delivered to your assigned teacher.'
        ]);
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        $input = getJsonInput();
        $sessionUser = requireAuth(['teacher', 'admin', 'supervisor']);
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $status = strtolower(trim($input['status'] ?? 'reviewed'));
        $remarks = trim($input['remarks'] ?? ($input['teacher_remarks'] ?? ''));

        if ($id <= 0) {
            jsonError('Invalid reason ID.', 400);
        }

        $stmt = $pdo->prepare("SELECT * FROM late_time_in_reasons WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $reasonRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$reasonRow) {
            jsonError('Late reason record not found.', 404);
        }

        $reviewerUser = $sessionUser['username'] ?? 'Teacher Coordinator';
        $upd = $pdo->prepare("
            UPDATE late_time_in_reasons 
            SET status = ?, reviewed_by = ?, teacher_remarks = ?, reviewed_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $upd->execute([$status, $reviewerUser, $remarks !== '' ? $remarks : null, $id]);

        $studentUser = $reasonRow['username'];
        $title = ($status === 'excused') ? 'Late Attendance Excused' : 'Late Reason Reviewed';
        $msg = "Your teacher has reviewed your late explanation for {$reasonRow['shift_date']} (Status: " . ucfirst($status) . ")." . ($remarks ? " Remarks: {$remarks}" : "");

        createNotification($pdo, $studentUser, 'student', 'attendance_reviewed', $title, $msg, $id);

        jsonSuccess([
            'id' => $id,
            'status' => $status,
            'teacherRemarks' => $remarks,
            'reviewedBy' => $reviewerUser,
            'message' => 'Late reason review updated successfully.'
        ]);
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
} catch (Throwable $e) {
    jsonError('Late reason processing failed: ' . $e->getMessage(), 500);
}
