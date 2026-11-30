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
        CREATE TABLE IF NOT EXISTS flagged_attendance (
            id INT AUTO_INCREMENT PRIMARY KEY,
            dtr_record_id INT NULL,
            student_id INT NULL,
            student_name VARCHAR(255) NOT NULL,
            username VARCHAR(50) NULL,
            flagged_by VARCHAR(100) NOT NULL,
            reason TEXT NOT NULL,
            time_in VARCHAR(50) NULL,
            time_out VARCHAR(50) NULL,
            hours DECIMAL(5,2) DEFAULT 0.00,
            status ENUM('pending', 'reviewed') NOT NULL DEFAULT 'pending',
            shift_date VARCHAR(50) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            reviewed_at TIMESTAMP NULL,
            INDEX idx_student_name (student_name),
            INDEX idx_username (username),
            INDEX idx_flagged_by (flagged_by),
            INDEX idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];

    function mapFlaggedRow(array $row): array {
        return [
            'id' => (int)$row['id'],
            'recordId' => $row['dtr_record_id'] !== null ? (int)$row['dtr_record_id'] : null,
            'studentId' => $row['student_id'] !== null ? (int)$row['student_id'] : null,
            'studentName' => $row['student_name'],
            'username' => $row['username'],
            'flaggedBy' => $row['flagged_by'],
            'reason' => $row['reason'],
            'timeIn' => $row['time_in'] ?: '—',
            'timeOut' => $row['time_out'] ?: '—',
            'hours' => (float)$row['hours'],
            'date' => $row['shift_date'] ?: date('Y-m-d', strtotime($row['created_at'])),
            'status' => $row['status'] ?: 'pending',
            'timestamp' => strtotime($row['created_at']) * 1000,
            'createdAt' => $row['created_at'],
            'reviewedAt' => $row['reviewed_at']
        ];
    }

    
    
    if ($method === 'GET') {
        $sessionUser = requireAuth(['teacher', 'admin', 'supervisor', 'student']);
        $callerRole = strtolower($sessionUser['role'] ?? '');

        $student = trim($_GET['student'] ?? $_GET['username'] ?? '');
        $status = trim($_GET['status'] ?? '');
        $recordId = isset($_GET['record_id']) ? (int)$_GET['record_id'] : 0;

        if ($callerRole === 'student') {
            $student = $sessionUser['username'];
        }

        $query = 'SELECT * FROM flagged_attendance WHERE 1=1';
        $params = [];

        if ($recordId > 0) {
            $query .= ' AND dtr_record_id = ?';
            $params[] = $recordId;
        }

        if ($student !== '') {
            $query .= ' AND (student_name LIKE ? OR username LIKE ?)';
            $params[] = "%{$student}%";
            $params[] = "%{$student}%";
        }

        if ($status !== '' && $status !== 'all') {
            $query .= ' AND status = ?';
            $params[] = $status;
        }

        $query .= ' ORDER BY created_at DESC LIMIT 100';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        jsonSuccess(array_map('mapFlaggedRow', $rows));
    }

    
    
    if ($method === 'POST') {
        $sessionUser = requireAuth(['teacher', 'admin', 'supervisor', 'student']);
        $callerRole = strtolower($sessionUser['role'] ?? '');
        $input = getJsonInput();
        $recordId = isset($input['recordId']) ? (int)$input['recordId'] : (isset($input['record_id']) ? (int)$input['record_id'] : null);
        $studentName = trim($input['studentName'] ?? $input['student_name'] ?? '');
        $username = trim($input['username'] ?? '');
        $flaggedBy = $sessionUser['username'] ?? trim($input['flaggedBy'] ?? 'teacher');
        if ($callerRole === 'student') {
            $username = $sessionUser['username'];
            $studentName = $sessionUser['name'] ?? $sessionUser['username'];
            $flaggedBy = 'system';
        }
        $reason = trim($input['reason'] ?? 'Attendance record flagged for review.');
        $date = trim($input['date'] ?? $input['shiftDate'] ?? $input['shift_date'] ?? date('Y-m-d'));
        $timeIn = trim($input['timeIn'] ?? $input['time_in'] ?? '—');
        $timeOut = trim($input['timeOut'] ?? $input['time_out'] ?? '—');
        $hours = (float)($input['hours'] ?? 0);

        // Prevent duplicate flagged record for the same student on the same shift date
        if ($username || $studentName) {
            $checkExisting = $pdo->prepare('SELECT id FROM flagged_attendance WHERE (username = ? OR student_name = ?) AND shift_date = ? LIMIT 1');
            $checkExisting->execute([$username, $studentName, $date]);
            $existingFlag = $checkExisting->fetch(PDO::FETCH_ASSOC);
            if ($existingFlag) {
                jsonSuccess(['id' => (int)$existingFlag['id'], 'status' => 'already_flagged']);
            }
        }

        if ($studentName === '' && $username === '' && $recordId) {
            
            $dtrStmt = $pdo->prepare('SELECT student_name, username, shift_date, time_in, time_out, hours_rendered FROM dtr_records WHERE id = ?');
            $dtrStmt->execute([$recordId]);
            $dtr = $dtrStmt->fetch(PDO::FETCH_ASSOC);
            if ($dtr) {
                $studentName = $dtr['student_name'];
                $username = $dtr['username'];
                if (!$date || $date === date('Y-m-d')) $date = $dtr['shift_date'];
                if ($timeIn === '—') $timeIn = $dtr['time_in'];
                if ($timeOut === '—') $timeOut = $dtr['time_out'];
                if ($hours === 0.0) $hours = (float)$dtr['hours_rendered'];
            }
        }

        if ($studentName === '' && $username === '') {
            jsonError('Student name or username is required to flag attendance.', 400);
        }

        $studentId = null;
        $profStmt = $pdo->prepare('SELECT id, email, full_name FROM student_profiles WHERE full_name LIKE ? OR email LIKE ? LIMIT 1');
        $profStmt->execute(["%{$studentName}%", "%{$username}%"]);
        $prof = $profStmt->fetch(PDO::FETCH_ASSOC);
        if ($prof) {
            $studentId = (int)$prof['id'];
            if (!$username) $username = $prof['email'];
            if (!$studentName) $studentName = $prof['full_name'];
        }

        $stmt = $pdo->prepare('
            INSERT INTO flagged_attendance (
                dtr_record_id, student_id, student_name, username, flagged_by, reason, time_in, time_out, hours, status, shift_date
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $recordId,
            $studentId,
            $studentName,
            $username ?: null,
            $flaggedBy,
            $reason,
            $timeIn,
            $timeOut,
            $hours,
            'pending',
            $date
        ]);

        $flagId = (int)$pdo->lastInsertId();

        if ($recordId && $recordId > 0) {
            $updateDtr = $pdo->prepare("
                UPDATE dtr_records
                SET teacher_status = 'flagged', status = 'Flagged', remarks = ?
                WHERE id = ?
            ");
            $updateDtr->execute([$reason, $recordId]);
        }

        if ($username || $studentName) {
            createNotification(
                $pdo,
                $username ?: $studentName,
                'student',
                'attendance_flagged',
                'Attendance Shift Flagged',
                "Your immersion shift on {$date} was flagged by {$flaggedBy}. Reason: {$reason}",
                $recordId ?: $flagId
            );
        }

        logAudit($pdo, $flaggedBy, null, 'FLAG_ATTENDANCE', 'attendance', $recordId ?: $flagId, 'success', "Flagged attendance for {$studentName} on {$date}: {$reason}");
        logActivity($pdo, $flaggedBy, 'teacher', 'attendance_flagged', 'Attendance Shift Flagged', "Flagged shift for {$studentName} on {$date}: {$reason}", $recordId ?: $flagId);

        $insertedStmt = $pdo->prepare('SELECT * FROM flagged_attendance WHERE id = ?');
        $insertedStmt->execute([$flagId]);
        $row = $insertedStmt->fetch(PDO::FETCH_ASSOC);

        jsonSuccess(mapFlaggedRow($row), 201);
    }

    
    
    if ($method === 'PATCH' || $method === 'PUT') {
        $sessionUser = requireAuth(['teacher', 'admin', 'supervisor']);
        $input = getJsonInput();
        $id = (int)($input['id'] ?? $_GET['id'] ?? 0);
        $recordId = (int)($input['recordId'] ?? $input['record_id'] ?? 0);
        $status = strtolower(trim($input['status'] ?? 'reviewed'));

        if ($id <= 0 && $recordId <= 0) {
            jsonError('Flag ID or recordId is required.');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE flagged_attendance SET status = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ?');
            $stmt->execute([$status, $id]);
        } else {
            $stmt = $pdo->prepare('UPDATE flagged_attendance SET status = ?, reviewed_at = CURRENT_TIMESTAMP WHERE dtr_record_id = ?');
            $stmt->execute([$status, $recordId]);
        }

        jsonSuccess(['reviewed' => true, 'status' => $status]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
