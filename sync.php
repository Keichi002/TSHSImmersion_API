<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed. Use POST.', 405);
}

try {
    $pdo = getConnection();
    $input = getJsonInput();

    $records = $input['records'] ?? [];
    $type = trim($input['type'] ?? 'mixed'); 

    if (!is_array($records) || empty($records)) {
        jsonError('No records provided for synchronization.', 400);
    }

    $results = [];

    foreach ($records as $record) {
        $localId = trim($record['localId'] ?? ($record['syncId'] ?? ''));
        $recordType = trim($record['type'] ?? $type);

        if ($localId === '') {
            $results[] = ['localId' => null, 'status' => 'failed', 'error' => 'Missing localId/syncId'];
            continue;
        }

        try {
            switch ($recordType) {
                case 'attendance':
                case 'dtr':
                    $result = syncAttendanceRecord($pdo, $record, $localId);
                    break;
                case 'journal':
                    $result = syncJournalRecord($pdo, $record, $localId);
                    break;
                case 'student':
                    $result = syncStudentRecord($pdo, $record, $localId);
                    break;
                default:
                    $result = ['status' => 'failed', 'error' => 'Unknown record type: ' . $recordType];
            }
        } catch (Throwable $e) {
            $result = ['status' => 'failed', 'error' => $e->getMessage()];
        }

        $results[] = array_merge(['localId' => $localId, 'type' => $recordType], $result);
    }

    $successCount = count(array_filter($results, fn($r) => in_array($r['status'] ?? '', ['synced', 'already_synced'], true)));
    $failCount = count($results) - $successCount;

    jsonSuccess([
        'results' => $results,
        'summary' => [
            'total' => count($results),
            'synced' => $successCount,
            'failed' => $failCount
        ]
    ]);

} catch (Throwable $e) {
    jsonError('Sync server error: ' . $e->getMessage(), 500);
}

function syncAttendanceRecord(PDO $pdo, array $record, string $localId): array {
    
    $check = $pdo->prepare('SELECT id FROM dtr_records WHERE sync_id = ? LIMIT 1');
    $check->execute([$localId]);
    if ($existing = $check->fetch(PDO::FETCH_ASSOC)) {
        return ['status' => 'already_synced', 'serverId' => (int)$existing['id']];
    }

    $username = trim($record['username'] ?? '');
    $studentName = trim($record['studentName'] ?? ($record['student_name'] ?? ''));
    $shiftDate = trim($record['date'] ?? ($record['shift_date'] ?? date('Y-m-d')));
    $timeIn = trim($record['timeIn'] ?? ($record['time_in'] ?? ''));
    $timeOut = trim($record['timeOut'] ?? ($record['time_out'] ?? ''));
    $hoursRendered = (float)($record['hours'] ?? ($record['hoursRendered'] ?? 0));
    $status = trim($record['status'] ?? 'Present');
    $locationIn = trim($record['locationIn'] ?? ($record['location_in'] ?? ''));
    $verificationMethod = trim($record['verificationMethod'] ?? 'facial_recognition');
    $photoData = trim($record['photoData'] ?? ($record['photo_data'] ?? ''));
    $teacherUsername = trim($record['teacherUsername'] ?? ($record['teacher_username'] ?? ''));
    $teacherId = isset($record['teacherId']) ? (int)$record['teacherId'] : null;
    $lrn = trim($record['lrn'] ?? '');
    $section = trim($record['section'] ?? '');
    $studentId = isset($record['studentId']) ? (int)$record['studentId'] : null;

    if ($username === '' || $shiftDate === '' || $timeIn === '') {
        return ['status' => 'failed', 'error' => 'Missing required fields: username, date, timeIn'];
    }

    $dupCheck = $pdo->prepare('SELECT id FROM dtr_records WHERE username = ? AND shift_date = ? AND time_in = ? LIMIT 1');
    $dupCheck->execute([$username, $shiftDate, $timeIn]);
    if ($dupRow = $dupCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->prepare('UPDATE dtr_records SET sync_id = ? WHERE id = ?')->execute([$localId, $dupRow['id']]);
        return ['status' => 'already_synced', 'serverId' => (int)$dupRow['id'], 'note' => 'Matched existing record by date+time'];
    }

    $stmt = $pdo->prepare('
        INSERT INTO dtr_records (
            username, student_name, shift_date, time_in, time_out, hours_rendered,
            status, location_in, verification_method, teacher_username, teacher_id,
            lrn, section, student_id, sync_id, offline_created, photo_data
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
    ');
    $stmt->execute([
        $username, $studentName, $shiftDate,
        $timeIn, $timeOut !== '' ? $timeOut : null, $hoursRendered,
        $status, $locationIn !== '' ? $locationIn : null, $verificationMethod,
        $teacherUsername !== '' ? $teacherUsername : null, $teacherId,
        $lrn !== '' ? $lrn : null, $section !== '' ? $section : null, $studentId,
        $localId, $photoData !== '' ? $photoData : null
    ]);

    $serverId = (int)$pdo->lastInsertId();
    return ['status' => 'synced', 'serverId' => $serverId];
}

function syncJournalRecord(PDO $pdo, array $record, string $localId): array {
    
    $check = $pdo->prepare('SELECT id FROM accomplishment_journals WHERE sync_id = ? LIMIT 1');
    $check->execute([$localId]);
    if ($existing = $check->fetch(PDO::FETCH_ASSOC)) {
        return ['status' => 'already_synced', 'serverId' => (int)$existing['id']];
    }

    $username = trim($record['username'] ?? '');
    $journalDate = trim($record['date'] ?? ($record['journal_date'] ?? date('Y-m-d')));
    $studentName = trim($record['studentName'] ?? ($record['student_name'] ?? ''));
    $companyName = trim($record['companyName'] ?? ($record['company_name'] ?? ''));
    $timeIn = trim($record['timeIn'] ?? ($record['time_in'] ?? ''));
    $timeOut = trim($record['timeOut'] ?? ($record['time_out'] ?? ''));
    $hoursRendered = (float)($record['hoursRendered'] ?? ($record['hours_rendered'] ?? 0));
    $tasksCompleted = trim($record['tasksCompleted'] ?? ($record['tasks_completed'] ?? ''));
    $skillsApplied = trim($record['skillsApplied'] ?? ($record['skills_applied'] ?? ''));
    $reflection = trim($record['reflection'] ?? '');
    $problemsEncountered = trim($record['problemsEncountered'] ?? ($record['problems_encountered'] ?? ''));
    $solutionsApplied = trim($record['solutionsApplied'] ?? ($record['solutions_applied'] ?? ''));

    if ($username === '' || $journalDate === '' || $tasksCompleted === '') {
        return ['status' => 'failed', 'error' => 'Missing required fields: username, date, tasksCompleted'];
    }

    $dupCheck = $pdo->prepare('SELECT id FROM accomplishment_journals WHERE username = ? AND journal_date = ? LIMIT 1');
    $dupCheck->execute([$username, $journalDate]);
    if ($dupRow = $dupCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->prepare('UPDATE accomplishment_journals SET sync_id = ? WHERE id = ?')->execute([$localId, $dupRow['id']]);
        return ['status' => 'already_synced', 'serverId' => (int)$dupRow['id'], 'note' => 'Matched by date'];
    }

    $stmt = $pdo->prepare('
        INSERT INTO accomplishment_journals (
            username, student_name, company_name, journal_date, time_in, time_out,
            hours_rendered, tasks_completed, skills_applied, reflection,
            problems_encountered, solutions_applied, status, sync_id, offline_created
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", ?, 1)
    ');
    $stmt->execute([
        $username, $studentName, $companyName !== '' ? $companyName : null,
        $journalDate, $timeIn !== '' ? $timeIn : null, $timeOut !== '' ? $timeOut : null,
        $hoursRendered, $tasksCompleted, $skillsApplied !== '' ? $skillsApplied : null,
        $reflection !== '' ? $reflection : null,
        $problemsEncountered !== '' ? $problemsEncountered : null,
        $solutionsApplied !== '' ? $solutionsApplied : null,
        $localId
    ]);

    $serverId = (int)$pdo->lastInsertId();
    return ['status' => 'synced', 'serverId' => $serverId];
}

function syncStudentRecord(PDO $pdo, array $record, string $localId): array {
    ensureStudentProfileNameColumns($pdo);

    $check = $pdo->prepare('SELECT id FROM student_profiles WHERE sync_id = ? LIMIT 1');
    $check->execute([$localId]);
    if ($existing = $check->fetch(PDO::FETCH_ASSOC)) {
        return ['status' => 'already_synced', 'serverId' => (int)$existing['id']];
    }

    $lrn = trim($record['lrn'] ?? '');
    $nameParts = resolvePersonNameParts($record);
    $fullName = $nameParts['fullName'];
    $firstName = $nameParts['firstName'];
    $middleName = $nameParts['middleName'];
    $lastName = $nameParts['lastName'];
    $suffix = $nameParts['suffix'];
    $email = trim($record['email'] ?? '');

    if ($lrn === '' || $fullName === '') {
        return ['status' => 'failed', 'error' => 'Missing required fields: lrn, fullName'];
    }

    $lrnCheck = $pdo->prepare('SELECT id FROM student_profiles WHERE lrn = ? LIMIT 1');
    $lrnCheck->execute([$lrn]);
    if ($lrnRow = $lrnCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->prepare('UPDATE student_profiles SET sync_id = ? WHERE id = ?')->execute([$localId, $lrnRow['id']]);
        return ['status' => 'already_synced', 'serverId' => (int)$lrnRow['id'], 'note' => 'LRN already exists'];
    }

    if ($email !== '') {
        $emailCheck = $pdo->prepare('SELECT id FROM student_profiles WHERE email = ? LIMIT 1');
        $emailCheck->execute([$email]);
        if ($emailRow = $emailCheck->fetch(PDO::FETCH_ASSOC)) {
            return ['status' => 'failed', 'error' => 'Email already registered to another student.', 'serverId' => (int)$emailRow['id']];
        }
    }

    $track = trim($record['track'] ?? 'TVL-ICT');
    $section = trim($record['section'] ?? 'A');
    $companyAssignment = trim($record['companyAssignment'] ?? ($record['company_assignment'] ?? ''));
    $teacherId = isset($record['teacherId']) ? (int)$record['teacherId'] : null;
    $teacherUsername = trim($record['teacherUsername'] ?? ($record['teacher_username'] ?? ''));
    $teacherName = trim($record['teacherName'] ?? ($record['teacher_name'] ?? ''));

    $stmt = $pdo->prepare('
        INSERT INTO student_profiles (
            full_name, first_name, middle_name, last_name, suffix, lrn, email, track, section, school_year,
            company_assignment, teacher_id, teacher_username, teacher_name,
            status, sync_id, offline_created
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "2026-2027", ?, ?, ?, ?, "active", ?, 1)
    ');
    $stmt->execute([
        $fullName,
        $firstName !== '' ? $firstName : null,
        $middleName !== '' ? $middleName : null,
        $lastName !== '' ? $lastName : null,
        $suffix !== '' ? $suffix : null,
        $lrn, $email !== '' ? $email : null,
        $track, $section, $companyAssignment !== '' ? $companyAssignment : null,
        $teacherId, $teacherUsername !== '' ? $teacherUsername : null,
        $teacherName !== '' ? $teacherName : null, $localId
    ]);

    $serverId = (int)$pdo->lastInsertId();
    return ['status' => 'synced', 'serverId' => $serverId];
}
