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
        CREATE TABLE IF NOT EXISTS system_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            academic_year VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            current_semester VARCHAR(20) NOT NULL DEFAULT '1st Semester',
            required_hours INT NOT NULL DEFAULT 80,
            required_documents TEXT NULL,
            notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
            core_system_version VARCHAR(20) NOT NULL DEFAULT '2.5.0',
            last_sql_backup DATETIME NULL,
            system_state VARCHAR(50) NOT NULL DEFAULT 'Operational',
            shift_start_time TIME NOT NULL DEFAULT '08:00:00',
            shift_end_time TIME NOT NULL DEFAULT '17:00:00',
            grace_period_minutes INT NOT NULL DEFAULT 5,
            late_threshold_minutes INT NOT NULL DEFAULT 15,
            workdays VARCHAR(50) NOT NULL DEFAULT 'Mon,Tue,Wed,Thu,Fri',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    foreach ([
        "ALTER TABLE system_settings ADD COLUMN current_semester VARCHAR(20) NOT NULL DEFAULT '1st Semester'",
        "ALTER TABLE system_settings ADD COLUMN shift_start_time TIME NOT NULL DEFAULT '08:00:00'",
        "ALTER TABLE system_settings ADD COLUMN shift_end_time TIME NOT NULL DEFAULT '17:00:00'",
        "ALTER TABLE system_settings ADD COLUMN grace_period_minutes INT NOT NULL DEFAULT 5",
        "ALTER TABLE system_settings ADD COLUMN late_threshold_minutes INT NOT NULL DEFAULT 15",
        "ALTER TABLE system_settings ADD COLUMN workdays VARCHAR(50) NOT NULL DEFAULT 'Mon,Tue,Wed,Thu,Fri'",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) {}
    }

    $method = $_SERVER['REQUEST_METHOD'];

    
    
    if ($method === 'GET') {
        $sessionUser = requireAuth(['admin', 'teacher', 'supervisor', 'student']);
        $stmt = $pdo->query('SELECT * FROM system_settings ORDER BY id ASC LIMIT 1');
        $row  = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $defaultDocs = 'Application Letter, Resume, Barangay Clearance, Police Clearance, Mayor\'s Clearance, Medical Certificate, Parent Consent';
            $ins = $pdo->prepare('INSERT INTO system_settings (academic_year, current_semester, required_hours, required_documents, notifications_enabled, core_system_version, system_state, shift_start_time, shift_end_time, grace_period_minutes, late_threshold_minutes, workdays) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute(['2026-2027', '1st Semester', 80, $defaultDocs, 1, '2.5.0', 'Operational', '08:00:00', '17:00:00', 5, 15, 'Mon,Tue,Wed,Thu,Fri']);
            $stmt = $pdo->query('SELECT * FROM system_settings ORDER BY id ASC LIMIT 1');
            $row  = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!empty($row['required_documents']) && stripos((string)$row['required_documents'], 'industry assignment') !== false) {
            $cleanedDocs = array_values(array_filter(
                array_map('trim', explode(',', (string)$row['required_documents'])),
                static fn($item) => $item !== '' && strtolower($item) !== 'industry assignment'
            ));
            $cleanedDocsStr = implode(', ', $cleanedDocs);
            $row['required_documents'] = $cleanedDocsStr;
            if (!empty($row['id'])) {
                try {
                    $pdo->prepare('UPDATE system_settings SET required_documents = ? WHERE id = ?')
                        ->execute([$cleanedDocsStr, (int)$row['id']]);
                } catch (Throwable $e) {}
            }
        }

        jsonSuccess([
            'id'                   => (int)$row['id'],
            'academicYear'         => $row['academic_year'],
            'currentSemester'      => $row['current_semester'] ?? '1st Semester',
            'requiredHours'        => (int)$row['required_hours'],
            'requiredDocuments'    => $row['required_documents'],
            'notificationsEnabled' => (bool)$row['notifications_enabled'],
            'coreSystemVersion'    => $row['core_system_version'],
            'lastSqlBackup'        => $row['last_sql_backup'],
            'systemState'          => $row['system_state'],
            'shiftStartTime'       => $row['shift_start_time'] ?? '08:00:00',
            'shiftEndTime'         => $row['shift_end_time'] ?? '17:00:00',
            'gracePeriodMinutes'   => (int)($row['grace_period_minutes'] ?? 5),
            'lateThresholdMinutes' => (int)($row['late_threshold_minutes'] ?? 15),
            'workdays'             => $row['workdays'] ?? 'Mon,Tue,Wed,Thu,Fri',
            'updatedAt'            => $row['updated_at']
        ]);
    }

    
    
    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $sessionUser = requireAuth(['admin']);
        $input  = getJsonInput();
        $actor  = actorFromRequest($input);

        $stmt    = $pdo->query('SELECT * FROM system_settings ORDER BY id ASC LIMIT 1');
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        $academicYear          = trim($input['academicYear'] ?? $input['academic_year'] ?? $existing['academic_year'] ?? '2026-2027');
        $currentSemester       = trim($input['currentSemester'] ?? $input['current_semester'] ?? $existing['current_semester'] ?? '1st Semester');
        $requiredHours         = (int)($input['requiredHours'] ?? $input['required_hours'] ?? $existing['required_hours'] ?? 80);
        $requiredDocuments     = trim($input['requiredDocuments'] ?? $input['required_documents'] ?? $existing['required_documents'] ?? '');
        $notificationsEnabled  = isset($input['notificationsEnabled'])
            ? ((bool)$input['notificationsEnabled'] ? 1 : 0)
            : (isset($input['notifications_enabled']) ? ((bool)$input['notifications_enabled'] ? 1 : 0) : ($existing['notifications_enabled'] ?? 1));
        $coreSystemVersion     = trim($input['coreSystemVersion'] ?? $input['core_system_version'] ?? $existing['core_system_version'] ?? '2.5.0');
        $lastSqlBackup         = $input['lastSqlBackup'] ?? $input['last_sql_backup'] ?? $existing['last_sql_backup'] ?? null;
        $systemState           = trim($input['systemState'] ?? $input['system_state'] ?? $existing['system_state'] ?? 'Operational');
        $shiftStartTime        = trim($input['shiftStartTime'] ?? $input['shift_start_time'] ?? $existing['shift_start_time'] ?? '08:00:00');
        $shiftEndTime          = trim($input['shiftEndTime'] ?? $input['shift_end_time'] ?? $existing['shift_end_time'] ?? '17:00:00');
        $gracePeriodMinutes    = (int)($input['gracePeriodMinutes'] ?? $input['grace_period_minutes'] ?? $existing['grace_period_minutes'] ?? 5);
        $lateThresholdMinutes  = (int)($input['lateThresholdMinutes'] ?? $input['late_threshold_minutes'] ?? $existing['late_threshold_minutes'] ?? 15);
        $workdays              = trim($input['workdays'] ?? $existing['workdays'] ?? 'Mon,Tue,Wed,Thu,Fri');

        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $shiftStartTime)) $shiftStartTime = '08:00:00';
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $shiftEndTime))   $shiftEndTime   = '17:00:00';
        $gracePeriodMinutes   = max(0, min(60, $gracePeriodMinutes));
        $lateThresholdMinutes = max(1, min(120, $lateThresholdMinutes));

        if ($existing) {
            $id = (int)$existing['id'];
            $pdo->prepare('
                UPDATE system_settings
                SET academic_year = ?, current_semester = ?, required_hours = ?, required_documents = ?,
                    notifications_enabled = ?, core_system_version = ?, last_sql_backup = ?, system_state = ?,
                    shift_start_time = ?, shift_end_time = ?, grace_period_minutes = ?, late_threshold_minutes = ?,
                    workdays = ?
                WHERE id = ?
            ')->execute([
                $academicYear, $currentSemester, $requiredHours, $requiredDocuments,
                $notificationsEnabled, $coreSystemVersion, $lastSqlBackup, $systemState,
                $shiftStartTime, $shiftEndTime, $gracePeriodMinutes, $lateThresholdMinutes,
                $workdays, $id
            ]);
        } else {
            $ins = $pdo->prepare('
                INSERT INTO system_settings (academic_year, current_semester, required_hours, required_documents,
                    notifications_enabled, core_system_version, last_sql_backup, system_state,
                    shift_start_time, shift_end_time, grace_period_minutes, late_threshold_minutes, workdays)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $ins->execute([
                $academicYear, $currentSemester, $requiredHours, $requiredDocuments,
                $notificationsEnabled, $coreSystemVersion, $lastSqlBackup, $systemState,
                $shiftStartTime, $shiftEndTime, $gracePeriodMinutes, $lateThresholdMinutes, $workdays
            ]);
            $id = (int)$pdo->lastInsertId();
        }

        logAudit($pdo, $actor['username'], $actor['userId'], 'Updated system settings', 'system_settings', $id, 'success',
            "SY: {$academicYear} | Sem: {$currentSemester} | Shift: {$shiftStartTime}-{$shiftEndTime} | Late Threshold: {$lateThresholdMinutes}min");

        jsonSuccess([
            'id'                   => $id,
            'academicYear'         => $academicYear,
            'currentSemester'      => $currentSemester,
            'requiredHours'        => $requiredHours,
            'requiredDocuments'    => $requiredDocuments,
            'notificationsEnabled' => (bool)$notificationsEnabled,
            'coreSystemVersion'    => $coreSystemVersion,
            'lastSqlBackup'        => $lastSqlBackup,
            'systemState'          => $systemState,
            'shiftStartTime'       => $shiftStartTime,
            'shiftEndTime'         => $shiftEndTime,
            'gracePeriodMinutes'   => $gracePeriodMinutes,
            'lateThresholdMinutes' => $lateThresholdMinutes,
            'workdays'             => $workdays,
            'updatedAt'            => date('Y-m-d H:i:s')
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
