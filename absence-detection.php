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
        CREATE TABLE IF NOT EXISTS absence_reasons (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            username VARCHAR(50) NOT NULL,
            absence_date DATE NOT NULL,
            reason TEXT NOT NULL,
            dtr_record_id INT DEFAULT NULL,
            submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ar_student (student_id),
            INDEX idx_ar_date (absence_date),
            UNIQUE KEY uk_ar (student_id, absence_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = requireAuth(['student', 'teacher', 'admin', 'supervisor']);
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    
    
    if ($method === 'GET') {
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
        $username = trim($_GET['username'] ?? '');
        $date = trim($_GET['date'] ?? '');

        if ($actorRole === 'student') {
            $username = $sessionUser['username'] ?? '';
            $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ? OR full_name = ? LIMIT 1');
            $stStmt->execute([$sessionUser['id'] ?? 0, $username, $sessionUser['fullName'] ?? '']);
            $studentId = (int)($stStmt->fetchColumn() ?: 0);
        }

        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
        $teacherUser = trim($_GET['teacher_username'] ?? '');

        $query = 'SELECT ar.*, sp.full_name, sp.section, sp.strand FROM absence_reasons ar LEFT JOIN student_profiles sp ON sp.id = ar.student_id WHERE 1=1';
        $params = [];
        if ($studentId > 0) {
            $query .= ' AND ar.student_id = ?';
            $params[] = $studentId;
        } elseif (!empty($username)) {
            $query .= ' AND ar.username = ?';
            $params[] = $username;
        }
        if ($teacherId > 0 || $teacherUser !== '') {
            $tCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser, $sessionUser);
            if ($tCtx['isMonitor']) {
                [$monSql, $monParams] = buildStudentMonitorScopeSql('sp', $tCtx);
                $query .= " AND {$monSql}";
                $params = array_merge($params, $monParams);
            } else {
                $query .= ' AND (sp.teacher_id = ? OR sp.teacher_username = ? OR sp.monitor_id = ? OR LOWER(TRIM(COALESCE(sp.monitor_username, ""))) = LOWER(TRIM(?)))';
                $params[] = $teacherId;
                $params[] = $teacherUser;
                $params[] = $teacherId;
                $params[] = $teacherUser;
            }
        }
        if (!empty($date)) {
            $query .= ' AND ar.absence_date = ?';
            $params[] = $date;
        }
        $query .= ' ORDER BY ar.absence_date DESC LIMIT 100';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        jsonSuccess(array_map(function($r) {
            return [
                'id' => (int)$r['id'],
                'studentId' => (int)$r['student_id'],
                'studentName' => $r['full_name'] ?? '',
                'username' => $r['username'],
                'section' => $r['section'] ?? '',
                'strand' => $r['strand'] ?? '',
                'absenceDate' => $r['absence_date'],
                'reason' => $r['reason'],
                'status' => $r['status'] ?? 'pending',
                'reviewedBy' => $r['reviewed_by'] ?? null,
                'teacherRemarks' => $r['teacher_remarks'] ?? null,
                'reviewedAt' => $r['reviewed_at'] ?? null,
                'dtrRecordId' => $r['dtr_record_id'] ? (int)$r['dtr_record_id'] : null,
                'submittedAt' => $r['submitted_at']
            ];
        }, $rows));
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();
        $action = trim($input['action'] ?? ($_GET['action'] ?? 'detect'));

        if ($action === 'explain' || !empty($input['reason'])) {
            if ($actorRole !== 'student' && $actorRole !== 'admin') {
                jsonError('Unauthorized: Only students can submit absence explanations.', 403);
            }
            $reason = trim($input['reason'] ?? '');
            $absenceDate = trim($input['absenceDate'] ?? ($input['absence_date'] ?? date('Y-m-d')));
            $studentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
            $username = trim($input['username'] ?? '');

            if (empty($reason)) {
                jsonError('Please provide a reason for absence.', 400);
            }

            if ($actorRole === 'student') {
                $username = $sessionUser['username'] ?? '';
                $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? OR email = ? OR full_name = ? LIMIT 1');
                $stStmt->execute([$sessionUser['id'] ?? 0, $username, $sessionUser['fullName'] ?? '']);
                $studentId = (int)($stStmt->fetchColumn() ?: 0);
            }

            if ($studentId <= 0 && !empty($username)) {
                $stStmt = $pdo->prepare('SELECT id FROM student_profiles WHERE email = ? OR full_name = ? LIMIT 1');
                $stStmt->execute([$username, $username]);
                $studentId = (int)($stStmt->fetchColumn() ?: 0);
            }

            if ($studentId <= 0) {
                jsonError('Valid student ID required.', 400);
            }

            $dtrStmt = $pdo->prepare("SELECT id FROM dtr_records WHERE (username = ? OR student_name = (SELECT full_name FROM student_profiles WHERE id = ?)) AND shift_date = ? LIMIT 1");
            $dtrStmt->execute([$username, $studentId, $absenceDate]);
            $dtrRecordId = $dtrStmt->fetchColumn() ?: null;

            $insStmt = $pdo->prepare("
                INSERT INTO absence_reasons (student_id, username, absence_date, reason, dtr_record_id, status)
                VALUES (?, ?, ?, ?, ?, 'pending')
                ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', submitted_at = CURRENT_TIMESTAMP
            ");
            $insStmt->execute([$studentId, $username, $absenceDate, $reason, $dtrRecordId]);

            if ($dtrRecordId) {
                try {
                    $upDtr = $pdo->prepare("UPDATE dtr_records SET absence_reason = ?, late_reason = ? WHERE id = ?");
                    $upDtr->execute([$reason, $reason, $dtrRecordId]);
                } catch (Throwable $e) {}
            }

            $teacherStmt = $pdo->prepare("SELECT full_name, teacher_username, company_assignment FROM student_profiles WHERE id = ?");
            $teacherStmt->execute([$studentId]);
            $spRow = $teacherStmt->fetch(PDO::FETCH_ASSOC);
            $teacherUser = $spRow['teacher_username'] ?? '';
            $stName = $spRow['full_name'] ?? $username;
            $comp = trim($spRow['company_assignment'] ?? '');

            if ($teacherUser) {
                createNotification($pdo, $teacherUser, 'teacher', 'absence_reason_submitted', 'Absence Reason Submitted', "Student {$stName} has submitted an explanation for absence on {$absenceDate}: \"{$reason}\"", $dtrRecordId);
            }

            // Notify assigned host company supervisor
            try {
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
                    createNotification($pdo, $sup, 'supervisor', 'absence_reason_submitted', 'Intern Absence Explanation', "Intern {$stName} submitted an explanation for absence on {$absenceDate}: \"{$reason}\"", $dtrRecordId);
                }
            } catch (Throwable $e) {}

            jsonSuccess(['success' => true, 'message' => 'Absence explanation submitted successfully and delivered to assigned teacher and workplace supervisor.']);
        }

        if ($actorRole !== 'teacher' && $actorRole !== 'admin') {
            jsonError('Unauthorized: Only teachers or admins can trigger absence detection.', 403);
        }

        $settStmt = $pdo->query("SELECT shift_start_time, shift_end_time, late_threshold_minutes, workdays FROM system_settings ORDER BY id ASC LIMIT 1");
        $settings = $settStmt->fetch(PDO::FETCH_ASSOC) ?: [
            'shift_start_time' => '08:00:00',
            'shift_end_time' => '17:00:00',
            'late_threshold_minutes' => 15,
            'workdays' => 'Mon,Tue,Wed,Thu,Fri'
        ];

        $shiftStart = $settings['shift_start_time'] ?? '08:00:00';
        $shiftEnd = trim((string)($settings['shift_end_time'] ?? '17:00:00'));
        if (preg_match('/^\d{2}:\d{2}$/', $shiftEnd)) {
            $shiftEnd .= ':00';
        } elseif (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $shiftEnd)) {
            $shiftEnd = '17:00:00';
        }
        $lateThreshold = (int)($settings['late_threshold_minutes'] ?? 15);
        $workdays = array_map('trim', explode(',', $settings['workdays'] ?? 'Mon,Tue,Wed,Thu,Fri'));

        $todayDate = date('Y-m-d');
        $todayDayOfWeek = date('D');

        if (!in_array($todayDayOfWeek, $workdays, true)) {
            jsonSuccess(['detected' => 0, 'message' => 'Today is not a scheduled work day.', 'studentNames' => []]);
        }

        $isManualCheck = !empty($input['manual']);
        $thresholdTime = date('H:i:s', strtotime($shiftStart) + ($lateThreshold * 60));
        $currentTime = date('H:i:s');

        if (!$isManualCheck && $currentTime < $shiftEnd) {
            jsonSuccess([
                'detected' => 0,
                'message' => 'Shift has not ended yet for today.',
                'studentNames' => []
            ]);
        }

        if ($isManualCheck && $currentTime < $thresholdTime) {
            jsonSuccess(['detected' => 0, 'message' => 'Shift threshold not yet reached for today.', 'studentNames' => []]);
        }

        $query = "SELECT sp.id, sp.full_name, sp.lrn, sp.section, sp.company_assignment, sp.teacher_id, sp.teacher_username, u.username, u.id as user_id
                  FROM student_profiles sp
                  INNER JOIN users u ON u.id = sp.user_id
                  WHERE LOWER(TRIM(COALESCE(sp.status, ''))) = 'active'
                    AND LOWER(TRIM(COALESCE(u.status, ''))) = 'active'
                    AND sp.company_assignment IS NOT NULL
                    AND TRIM(sp.company_assignment) != ''
                    AND LOWER(TRIM(sp.company_assignment)) NOT IN ('not assigned', 'unassigned', 'none', 'null')
                    AND (u.created_at IS NULL OR u.created_at <= ?)";
        $params = ["{$todayDate} {$shiftEnd}"];

        if ($actorRole === 'teacher' && !empty($sessionUser['username'])) {
            $query .= " AND (sp.teacher_username = ? OR sp.monitor_username = ?)";
            $params[] = $sessionUser['username'];
            $params[] = $sessionUser['username'];
        }

        $stStmt = $pdo->prepare($query);
        $stStmt->execute($params);
        $activeStudents = $stStmt->fetchAll(PDO::FETCH_ASSOC);

        $detected = 0;
        $studentNames = [];
        $shiftEndLabel = date('g:i A', strtotime("{$todayDate} {$shiftEnd}"));
        $absentRemark = $isManualCheck
            ? 'Marked absent via manual coordinator absence check'
            : "Automatically marked Absent (Did not time in before shift end at {$shiftEndLabel})";

        $dtrCheckStmt = $pdo->prepare("SELECT id, status, time_in FROM dtr_records WHERE (student_id = ? OR LOWER(TRIM(COALESCE(username, ''))) = LOWER(TRIM(?)) OR LOWER(TRIM(COALESCE(student_name, ''))) = LOWER(TRIM(?))) AND shift_date = ? LIMIT 1");
        $dtrInsertStmt = $pdo->prepare("
            INSERT INTO dtr_records
            (student_id, student_name, username, lrn, section, company_name, teacher_id, teacher_username, shift_date, time_in, time_out, total_duration, hours_rendered, status, remarks, verification_method)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, '0h 0m', 0.00, 'Absent', ?, ?)
        ");

        foreach ($activeStudents as $student) {
            $sUser = $student['username'] ?: $student['full_name'];
            $sName = $student['full_name'];

            $dtrCheckStmt->execute([(int)$student['id'], $sUser, $sName, $todayDate]);
            $existingDtr = $dtrCheckStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existingDtr) {
                $dtrInsertStmt->execute([
                    (int)$student['id'],
                    $sName,
                    $sUser,
                    $student['lrn'] ?? '',
                    $student['section'] ?? '',
                    $student['company_assignment'] ?? '',
                    !empty($student['teacher_id']) ? (int)$student['teacher_id'] : null,
                    $student['teacher_username'] ?? null,
                    $todayDate,
                    $absentRemark,
                    $isManualCheck ? 'teacher' : 'system'
                ]);
                $newDtrId = (int)$pdo->lastInsertId();

                if (!empty($student['username'])) {
                    createNotification(
                        $pdo,
                        $student['username'],
                        'student',
                        'absence_alert',
                        'Absence Recorded for Today',
                        "You have been marked absent for today ({$todayDate}) because no attendance was recorded before shift end ({$shiftEndLabel}). Please submit your absence explanation.",
                        $newDtrId
                    );
                }

                if (!empty($student['teacher_username'])) {
                    createNotification(
                        $pdo,
                        $student['teacher_username'],
                        'teacher',
                        'student_absent',
                        'Student Marked Absent',
                        "Student {$sName} ({$student['section']}) was marked absent for {$todayDate}.",
                        $newDtrId
                    );
                }

                $detected++;
                $studentNames[] = $sName;
            }
        }

        jsonSuccess([
            'detected' => $detected,
            'currentTime' => $currentTime,
            'thresholdTime' => $thresholdTime,
            'studentNames' => $studentNames
        ]);
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        if ($actorRole !== 'teacher' && $actorRole !== 'admin' && $actorRole !== 'supervisor') {
            jsonError('Unauthorized: Only teachers, supervisors, or admins can review absence explanations.', 403);
        }
        $input = getJsonInput();
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $status = strtolower(trim($input['status'] ?? 'reviewed'));
        $remarks = trim($input['remarks'] ?? ($input['teacher_remarks'] ?? ''));

        if ($id <= 0) {
            jsonError('Invalid reason ID.', 400);
        }

        $stmt = $pdo->prepare("SELECT * FROM absence_reasons WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $reasonRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$reasonRow) {
            jsonError('Absence reason record not found.', 404);
        }

        $reviewerUser = $sessionUser['username'] ?? 'Teacher Coordinator';
        $upd = $pdo->prepare("
            UPDATE absence_reasons 
            SET status = ?, reviewed_by = ?, teacher_remarks = ?, reviewed_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $upd->execute([$status, $reviewerUser, $remarks !== '' ? $remarks : null, $id]);

        if ($status === 'excused' && !empty($reasonRow['dtr_record_id'])) {
            try {
                $pdo->prepare("UPDATE dtr_records SET status = 'Excused', remarks = ? WHERE id = ?")
                    ->execute(["Absence excused by {$reviewerUser}: {$remarks}", (int)$reasonRow['dtr_record_id']]);
            } catch (Throwable $e) {}
        }

        $studentUser = $reasonRow['username'];
        $title = ($status === 'excused') ? 'Absence Excused' : 'Absence Reason Reviewed';
        $msg = "Your teacher has reviewed your absence explanation for {$reasonRow['absence_date']} (Status: " . ucfirst($status) . ")." . ($remarks ? " Remarks: {$remarks}" : "");

        createNotification($pdo, $studentUser, 'student', 'attendance_reviewed', $title, $msg, $id);

        jsonSuccess([
            'id' => $id,
            'status' => $status,
            'teacherRemarks' => $remarks,
            'reviewedBy' => $reviewerUser,
            'message' => 'Absence explanation review updated successfully.'
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
