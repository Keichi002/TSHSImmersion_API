<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/lib/SimpleXlsxReader.php';
require_once __DIR__ . '/lib/RosterImportParser.php';

setCorsHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonError('Method not allowed. Only POST is supported.', 405);
    }

    $pdo = getConnection();
    ensureStudentProfileNameColumns($pdo);
    $sessionUser = requireAuth(['teacher', 'admin']);
    $teacherId = (int)($sessionUser['id'] ?? 0);
    $teacherUsername = $sessionUser['username'] ?? '';
    $userRole = strtolower($sessionUser['role'] ?? '');

    $reqTeacherId = isset($_POST['teacher_id']) ? (int)$_POST['teacher_id'] : (isset($_POST['teacherId']) ? (int)$_POST['teacherId'] : 0);
    $reqTeacherUser = trim($_POST['teacher_username'] ?? $_POST['teacherUsername'] ?? $_POST['actorUsername'] ?? '');
    $allowedTargetTeacherRoles = ['teacher', 'adviser', 'monitor', 'coordinator', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'admin'];

    // Allow admin OR multi-tab teacher session (when another teacher/monitor/supervisor owns PHPSESSID) to resolve verified target teacher
    if ($reqTeacherId > 0 || $reqTeacherUser !== '') {
        $u = lookupUserByUsernameOrId($pdo, $reqTeacherUser, $reqTeacherId);
        if ($u && ($userRole === 'admin' || in_array(strtolower(trim($u['role'] ?? '')), $allowedTargetTeacherRoles, true))) {
            $teacherId = (int)$u['id'];
            $teacherUsername = $u['username'];
        }
    }

    $teacherName = trim($_POST['teacher_name'] ?? $_POST['teacherName'] ?? '');
    $teacherSection = '';
    $teacherTrack = '';
    if ($teacherId > 0) {
        $tStmt = $pdo->prepare('SELECT full_name, section_assignment, track FROM users WHERE id = ?');
        $tStmt->execute([$teacherId]);
        $tRow = $tStmt->fetch(PDO::FETCH_ASSOC);
        if ($tRow) {
            if (empty($teacherName) && !empty($tRow['full_name'])) {
                $teacherName = $tRow['full_name'];
            }
            if (!empty($tRow['section_assignment'])) {
                $teacherSection = trim($tRow['section_assignment']);
            }
            if (!empty($tRow['track'])) {
                $teacherTrack = trim($tRow['track']);
            }
        }
    }
    if ($teacherTrack === '' && $teacherSection !== '') {
        if ($teacherName !== '') {
            $arStmt = $pdo->prepare('SELECT strand_code FROM academic_records WHERE LOWER(TRIM(section_name)) = LOWER(TRIM(?)) AND LOWER(TRIM(COALESCE(teacher_name, ""))) = LOWER(TRIM(?)) LIMIT 1');
            $arStmt->execute([$teacherSection, $teacherName]);
        } else {
            $arStmt = $pdo->prepare('SELECT strand_code FROM academic_records WHERE LOWER(TRIM(section_name)) = LOWER(TRIM(?)) LIMIT 1');
            $arStmt->execute([$teacherSection]);
        }
        $arTrack = $arStmt->fetchColumn();
        if (!empty($arTrack)) {
            $teacherTrack = trim((string)$arTrack);
        }
    }
    if ($teacherTrack === '' && $teacherName !== '') {
        $arStmt2 = $pdo->prepare('SELECT strand_code, section_name FROM academic_records WHERE teacher_name = ? LIMIT 1');
        $arStmt2->execute([$teacherName]);
        $arRow = $arStmt2->fetch(PDO::FETCH_ASSOC);
        if ($arRow) {
            if ($teacherTrack === '' && !empty($arRow['strand_code'])) {
                $teacherTrack = $arRow['strand_code'];
            }
            if ($teacherSection === '' && !empty($arRow['section_name'])) {
                $teacherSection = $arRow['section_name'];
            }
        }
    }
    if (empty($teacherName)) {
        $teacherName = '';
    }

    $fileKey = null;
    foreach (['file', 'roster', 'excel', 'rosterFile'] as $k) {
        if (isset($_FILES[$k]) && is_array($_FILES[$k]) && $_FILES[$k]['error'] === UPLOAD_ERR_OK) {
            $fileKey = $k;
            break;
        }
    }

    if (!$fileKey) {
        $err = $_FILES['file']['error'] ?? 'No file provided';
        jsonError('Please select a valid .xlsx or .csv Excel roster file to upload. (Error: ' . $err . ')', 400);
    }

    $uploadedFile = $_FILES[$fileKey];
    $tmpPath = $uploadedFile['tmp_name'];
    $origName = $uploadedFile['name'] ?? 'roster.xlsx';

    if (!file_exists($tmpPath) || filesize($tmpPath) === 0) {
        jsonError('Uploaded file is empty or could not be read.', 400);
    }

    $parsedRoster = RosterImportParser::parseFile($tmpPath);
    $parsedRows = $parsedRoster['rows'] ?? [];
    $selectedSheetName = $parsedRoster['sheetName'] ?? '';
    if (empty($parsedRows)) {
        jsonError('No readable student rows found in the uploaded file. Please ensure the sheet has headers (Timestamp / Submission Timestamp, First Name, Last Name, LRN / Learner Reference Number (LRN), Contact Email, SEX (Gender)) and data rows.', 400);
    }

    $addedCount = 0;
    $updatedCount = 0;
    $skippedRows = [];

    $checkStmt = $pdo->prepare('SELECT id FROM student_roster_imports WHERE teacher_id = ? AND lrn = ?');
    $updateStmt = $pdo->prepare('UPDATE student_roster_imports SET full_name = ?, first_name = COALESCE(NULLIF(?, ""), first_name), middle_name = COALESCE(NULLIF(?, ""), middle_name), last_name = COALESCE(NULLIF(?, ""), last_name), email = COALESCE(NULLIF(?, ""), NULLIF(email, "")), dob = COALESCE(NULLIF(?, ""), dob), age = COALESCE(?, age), place_of_birth = COALESCE(NULLIF(?, ""), place_of_birth), gender = COALESCE(NULLIF(?, ""), gender), civil_status = COALESCE(NULLIF(?, ""), civil_status), contact_number = COALESCE(NULLIF(?, ""), contact_number), track = COALESCE(NULLIF(?, ""), track), section = COALESCE(NULLIF(?, ""), section), is_claimed = 1 WHERE id = ?');
    $insertStmt = $pdo->prepare('
        INSERT INTO student_roster_imports (teacher_id, teacher_username, full_name, first_name, middle_name, last_name, lrn, email, dob, age, place_of_birth, gender, civil_status, contact_number, track, section, is_claimed)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
    ');

    $spCheckStmt = $pdo->prepare('SELECT id, teacher_id FROM student_profiles WHERE lrn = ? LIMIT 1');
    $spUpdateStmt = $pdo->prepare('
        UPDATE student_profiles
        SET full_name = ?,
            first_name = COALESCE(NULLIF(?, ""), first_name),
            middle_name = COALESCE(NULLIF(?, ""), middle_name),
            last_name = COALESCE(NULLIF(?, ""), last_name),
            email = COALESCE(NULLIF(?, ""), NULLIF(email, "")),
            dob = COALESCE(NULLIF(?, ""), dob),
            age = COALESCE(?, age),
            place_of_birth = COALESCE(NULLIF(?, ""), place_of_birth),
            gender = COALESCE(NULLIF(?, ""), gender),
            civil_status = COALESCE(NULLIF(?, ""), civil_status),
            contact_number = COALESCE(NULLIF(?, ""), contact_number),
            track = COALESCE(NULLIF(?, ""), track),
            section = COALESCE(NULLIF(?, ""), section),
            company_assignment = COALESCE(NULLIF(?, ""), company_assignment),
            status = "active",
            teacher_id = ?,
            teacher_username = ?,
            teacher_name = ?
        WHERE id = ?
    ');
    $spInsertStmt = $pdo->prepare('
        INSERT INTO student_profiles (
            full_name, first_name, middle_name, last_name, lrn, email, dob, age, place_of_birth, gender, civil_status, contact_number, track, section, school_year, company_assignment, status,
            teacher_id, teacher_username, teacher_name
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "2026-2027", ?, "active",
            ?, ?, ?
        )
    ');

    $isPreview = !empty($_GET['preview']) || !empty($_POST['preview']);
    $userExistsStmt = $pdo->prepare('SELECT 1 FROM users WHERE id = ? LIMIT 1');
    $isOrphanStudentProfile = function (array $row) use ($userExistsStmt): bool {
        if (strtolower(trim((string)($row['status'] ?? 'active'))) !== 'active') {
            return true;
        }
        $uId = (int)($row['user_id'] ?? 0);
        if ($uId > 0) {
            $userExistsStmt->execute([$uId]);
            return !$userExistsStmt->fetchColumn();
        }
        $tId = (int)($row['teacher_id'] ?? 0);
        if ($tId > 0) {
            $userExistsStmt->execute([$tId]);
            return !$userExistsStmt->fetchColumn();
        }
        return false;
    };
    $emailConflictStmt = $pdo->prepare('SELECT id, lrn, full_name, user_id, teacher_id, status FROM student_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) AND lrn != ? LIMIT 1');

    $previewRows = [];
    $importedRows = [];

    foreach ($parsedRows as $entry) {
        $rowNum = (int)($entry['rowNum'] ?? 0);
        $rawFirstName = trim((string)($entry['firstName'] ?? ''));
        $rawMiddleName = trim((string)($entry['middleName'] ?? ''));
        $rawLastName = trim((string)($entry['lastName'] ?? ''));
        $fullName = formatFormalTitleCase((string)($entry['fullName'] ?? ''));
        if ($fullName === '' && ($rawFirstName !== '' || $rawLastName !== '')) {
            $fullName = formatFormalTitleCase(trim(implode(' ', array_filter([$rawFirstName, $rawMiddleName, $rawLastName], fn($v) => $v !== ''))));
        }
        $nameParts = resolvePersonNameParts([
            'fullName' => $fullName,
            'firstName' => $rawFirstName,
            'middleName' => $rawMiddleName,
            'lastName' => $rawLastName,
        ]);
        $firstName = $nameParts['firstName'];
        $middleName = $nameParts['middleName'];
        $lastName = $nameParts['lastName'];
        $fullName = $nameParts['fullName'] !== '' ? formatFormalTitleCase($nameParts['fullName']) : $fullName;
        $lrn = trim((string)($entry['lrn'] ?? ''));
        $email = strtolower(trim((string)($entry['email'] ?? '')));
        $birthDate = trim((string)($entry['birthDate'] ?? $entry['dob'] ?? ''));
        $age = isset($entry['age']) && $entry['age'] !== '' && $entry['age'] !== null ? (int)$entry['age'] : null;
        $placeOfBirth = trim((string)($entry['placeOfBirth'] ?? ''));
        $gender = trim((string)($entry['gender'] ?? ''));
        $civilStatus = trim((string)($entry['civilStatus'] ?? ''));
        $contactNumber = trim((string)($entry['contactNumber'] ?? ''));
        $track = !empty($entry['track']) ? trim((string)$entry['track']) : ($teacherTrack !== '' ? $teacherTrack : 'TVL-ICT');
        $section = !empty($entry['section']) ? formatFormalTitleCase((string)$entry['section']) : ($teacherSection !== '' ? formatFormalTitleCase($teacherSection) : 'A');
        $company = !empty($entry['company']) ? formatFormalTitleCase((string)$entry['company']) : null;

        if ($fullName === '' || $lrn === '') {
            $reason = 'Missing ' . ($fullName === '' ? 'Full Name' : 'LRN');
            $skippedRows[] = [
                'row' => $rowNum,
                'name' => $fullName,
                'lrn' => $lrn,
                'email' => $email,
                'birthDate' => $birthDate,
                'age' => $age,
                'placeOfBirth' => $placeOfBirth,
                'gender' => $gender,
                'civilStatus' => $civilStatus,
                'contact' => $contactNumber,
                'status' => 'invalid',
                'reason' => $reason
            ];
            $previewRows[] = [
                'row' => $rowNum,
                'name' => $fullName,
                'firstName' => $firstName,
                'lastName' => $lastName,
                'lrn' => $lrn,
                'email' => $email,
                'birthDate' => $birthDate,
                'age' => $age,
                'placeOfBirth' => $placeOfBirth,
                'gender' => $gender,
                'civilStatus' => $civilStatus,
                'contact' => $contactNumber,
                'track' => $track,
                'section' => $section,
                'status' => 'invalid',
                'reason' => $reason
            ];
            continue;
        }

        if ($email !== '') {
            $emailConflictStmt->execute([$email, $lrn]);
            $conflictRow = $emailConflictStmt->fetch(PDO::FETCH_ASSOC);
            if ($conflictRow && $isOrphanStudentProfile($conflictRow)) {
                if (!$isPreview) {
                    try {
                        $pdo->prepare('DELETE FROM student_profiles WHERE id = ?')->execute([(int)$conflictRow['id']]);
                    } catch (Throwable $e) {}
                }
                $conflictRow = null;
            }
            if ($conflictRow) {
                $reason = 'Email already registered to another student (' . $conflictRow['full_name'] . ')';
                $skippedRows[] = [
                    'row' => $rowNum,
                    'name' => $fullName,
                    'lrn' => $lrn,
                    'email' => $email,
                    'birthDate' => $birthDate,
                    'age' => $age,
                    'placeOfBirth' => $placeOfBirth,
                    'gender' => $gender,
                    'civilStatus' => $civilStatus,
                    'contact' => $contactNumber,
                    'status' => 'duplicate_email',
                    'reason' => $reason
                ];
                $previewRows[] = [
                    'row' => $rowNum,
                    'name' => $fullName,
                    'firstName' => $firstName,
                    'lastName' => $lastName,
                    'lrn' => $lrn,
                    'email' => $email,
                    'birthDate' => $birthDate,
                    'age' => $age,
                    'placeOfBirth' => $placeOfBirth,
                    'gender' => $gender,
                    'civilStatus' => $civilStatus,
                    'contact' => $contactNumber,
                    'track' => $track,
                    'section' => $section,
                    'status' => 'duplicate_email',
                    'reason' => $reason
                ];
                continue;
            }
        }

        $spCheckStmt->execute([$lrn]);
        $spExisting = $spCheckStmt->fetch(PDO::FETCH_ASSOC);

        if ($isPreview) {
            if ($spExisting) {
                $updatedCount++;
                $rowStatus = 'update';
                $rowReason = 'Existing LRN (will update profile)';
            } else {
                $addedCount++;
                $rowStatus = 'new';
                $rowReason = 'Valid new student';
            }
            $previewRows[] = [
                'row' => $rowNum,
                'name' => $fullName,
                'firstName' => $firstName,
                'lastName' => $lastName,
                'lrn' => $lrn,
                'email' => $email,
                'birthDate' => $birthDate,
                'age' => $age,
                'placeOfBirth' => $placeOfBirth,
                'gender' => $gender,
                'civilStatus' => $civilStatus,
                'contact' => $contactNumber,
                'track' => $track,
                'section' => $section,
                'status' => $rowStatus,
                'reason' => $rowReason
            ];
            continue;
        }

        if ($spExisting) {
            $spUpdateStmt->execute([
                $fullName,
                $firstName !== '' ? $firstName : null,
                $middleName !== '' ? $middleName : null,
                $lastName !== '' ? $lastName : null,
                $email !== '' ? $email : null,
                $birthDate !== '' ? $birthDate : null,
                $age,
                $placeOfBirth !== '' ? $placeOfBirth : null,
                $gender !== '' ? $gender : null,
                $civilStatus !== '' ? $civilStatus : null,
                $contactNumber !== '' ? $contactNumber : null,
                $track,
                $section,
                $company,
                $teacherId,
                $teacherUsername,
                $teacherName,
                (int)$spExisting['id']
            ]);
            $updatedCount++;
        } else {
            purgeOrphanedDataForNewUser($pdo, 'student', [
                'email'    => $email,
                'fullName' => $fullName,
                'lrn'      => $lrn,
            ]);
            $spInsertStmt->execute([
                $fullName,
                $firstName !== '' ? $firstName : null,
                $middleName !== '' ? $middleName : null,
                $lastName !== '' ? $lastName : null,
                $lrn,
                $email !== '' ? $email : null,
                $birthDate !== '' ? $birthDate : null,
                $age,
                $placeOfBirth !== '' ? $placeOfBirth : null,
                $gender !== '' ? $gender : null,
                $civilStatus !== '' ? $civilStatus : null,
                $contactNumber !== '' ? $contactNumber : null,
                $track,
                $section,
                $company,
                $teacherId,
                $teacherUsername,
                $teacherName
            ]);
            $addedCount++;
        }

        try {
            $checkStmt->execute([$teacherId, $lrn]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $updateStmt->execute([
                    $fullName,
                    $firstName !== '' ? $firstName : null,
                    $middleName !== '' ? $middleName : null,
                    $lastName !== '' ? $lastName : null,
                    $email !== '' ? $email : null,
                    $birthDate !== '' ? $birthDate : null,
                    $age,
                    $placeOfBirth !== '' ? $placeOfBirth : null,
                    $gender !== '' ? $gender : null,
                    $civilStatus !== '' ? $civilStatus : null,
                    $contactNumber !== '' ? $contactNumber : null,
                    $track,
                    $section,
                    (int)$existing['id']
                ]);
            } else {
                $insertStmt->execute([
                    $teacherId,
                    $teacherUsername,
                    $fullName,
                    $firstName !== '' ? $firstName : null,
                    $middleName !== '' ? $middleName : null,
                    $lastName !== '' ? $lastName : null,
                    $lrn,
                    $email !== '' ? $email : null,
                    $birthDate !== '' ? $birthDate : null,
                    $age,
                    $placeOfBirth !== '' ? $placeOfBirth : null,
                    $gender !== '' ? $gender : null,
                    $civilStatus !== '' ? $civilStatus : null,
                    $contactNumber !== '' ? $contactNumber : null,
                    $track,
                    $section
                ]);
            }
        } catch (Throwable $sriErr) {}

        $importedRows[] = [
            'name' => $fullName,
            'fullName' => $fullName,
            'firstName' => $firstName,
            'middleName' => $middleName,
            'lastName' => $lastName,
            'lrn' => $lrn,
            'email' => $email,
            'birthDate' => $birthDate,
            'dob' => $birthDate,
            'age' => $age,
            'placeOfBirth' => $placeOfBirth,
            'gender' => $gender,
            'civilStatus' => $civilStatus,
            'contact' => $contactNumber,
            'contactNumber' => $contactNumber,
            'track' => $track,
            'section' => $section
        ];
    }

    if ($isPreview) {
        $totalProcessed = $addedCount + $updatedCount + count($skippedRows);
        jsonSuccess([
            'preview' => true,
            'sheetName' => $selectedSheetName,
            'totalProcessed' => $totalProcessed,
            'newCount' => $addedCount,
            'updateCount' => $updatedCount,
            'invalidCount' => count($skippedRows),
            'rows' => $previewRows,
            'message' => "Preview generated: {$addedCount} new, {$updatedCount} to update, " . count($skippedRows) . " invalid/conflicts."
        ]);
    }

    // Student profiles are imported to advisory roster without user accounts by default (user_id = NULL).
    // Accounts are created when teacher or admin explicitly adds an account with a password.

    $totalProcessed = $addedCount + $updatedCount + count($skippedRows);
    $summary = "{$addedCount} added, {$updatedCount} updated, " . count($skippedRows) . " skipped";

    $rosterDir = __DIR__ . '/uploads/rosters';
    if (!is_dir($rosterDir)) {
        @mkdir($rosterDir, 0755, true);
    }
    $safeTeacher = preg_replace('/[^a-zA-Z0-9_-]/', '_', $teacherUsername ?: "teacher_{$teacherId}");
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'xls', 'csv'])) $ext = 'xlsx';
    $savedFileName = "roster_{$teacherId}_{$safeTeacher}.{$ext}";
    $savedFilePath = $rosterDir . '/' . $savedFileName;
    @copy($tmpPath, $savedFilePath);

    $fileMeta = [
        'fileName' => $origName,
        'savedName' => $savedFileName,
        'fileUrl' => 'uploads/rosters/' . $savedFileName,
        'fileSize' => file_exists($savedFilePath) ? filesize($savedFilePath) : filesize($tmpPath),
        'uploadedAt' => date('Y-m-d H:i:s'),
        'totalProcessed' => $totalProcessed,
        'added' => $addedCount,
        'updated' => $updatedCount
    ];
    @file_put_contents($rosterDir . "/roster_meta_{$teacherId}.json", json_encode($fileMeta));

    logAudit($pdo, $teacherUsername, $teacherId, 'Imported Student Roster Excel', 'roster_import', null, 'success', "Imported {$addedCount} new, updated {$updatedCount}, skipped " . count($skippedRows) . " from {$origName}");

    jsonSuccess([
        'sheetName' => $selectedSheetName,
        'teacherId' => $teacherId,
        'teacherUsername' => $teacherUsername,
        'totalProcessed' => $totalProcessed,
        'added' => $addedCount,
        'updated' => $updatedCount,
        'skipped' => count($skippedRows),
        'skippedRows' => $skippedRows,
        'importedRows' => $importedRows,
        'summary' => $summary,
        'fileMeta' => $fileMeta,
        'message' => "Roster import complete: {$summary}."
    ]);

} catch (PDOException $e) {
    jsonError('Database error during roster import: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError('Error importing roster: ' . $e->getMessage(), 500);
}
