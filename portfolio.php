<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const DEPED_ACTIVITIES = [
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
    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();
    $actorRole = strtolower($sessionUser['role'] ?? 'guest');

    if ($method === 'GET') {
        $reqActionEarly = strtolower(trim($_GET['action'] ?? ''));

        // Helper to resolve uploaded file path (supports moved workspace folders)
        $resolveUploadedFilePath = static fn(string $rawPath): ?string => resolveStoredUploadPath($rawPath);

        // Stream official portfolio template PDF (fallback for cross-origin / standalone web)
        if ($reqActionEarly === 'get_template') {
            $tplPath = __DIR__ . '/storage/templates/PORTFOLIO-2025.pdf';
            if (!is_file($tplPath)) {
                http_response_code(404);
                exit('Portfolio template not found.');
            }
            applyCorsHeaders('GET, OPTIONS');
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="PORTFOLIO-2025.pdf"');
            header('Content-Length: ' . filesize($tplPath));
            while (ob_get_level()) { ob_end_clean(); }
            readfile($tplPath);
            exit;
        }

        // Stream an uploaded Requirements & Documents file for portfolio embedding/merging
        if ($reqActionEarly === 'get_file') {
            $fileId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($fileId <= 0) {
                http_response_code(400);
                exit('Invalid file ID.');
            }

            $fStmt = $pdo->prepare('SELECT * FROM files WHERE id = ? LIMIT 1');
            $fStmt->execute([$fileId]);
            $fileRow = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$fileRow) {
                http_response_code(404);
                exit('File record not found.');
            }

            // Authentication & access check: session user OR valid matching query param
            $reqUserParam = trim($_GET['username'] ?? ($_GET['actorUsername'] ?? ''));
            $authUser = null;
            try {
                $authUser = requireAuth(['admin', 'teacher', 'adviser', 'monitor', 'supervisor', 'student']);
            } catch (Throwable $e) {}

            if (!$authUser && !empty($reqUserParam)) {
                $uStmt = $pdo->prepare('SELECT id, username, role FROM users WHERE username = ? OR email = ? LIMIT 1');
                $uStmt->execute([$reqUserParam, $reqUserParam]);
                $authUser = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$authUser) {
                    $spCheck = $pdo->prepare('SELECT id, user_id, email, full_name FROM student_profiles WHERE LOWER(full_name) = LOWER(?) OR LOWER(REPLACE(full_name, " ", ".")) = LOWER(?) OR email = ? LIMIT 1');
                    $spCheck->execute([$reqUserParam, $reqUserParam, $reqUserParam]);
                    $spFound = $spCheck->fetch(PDO::FETCH_ASSOC);
                    if ($spFound) {
                        $authUser = ['id' => (int)$spFound['user_id'], 'username' => $reqUserParam, 'role' => 'student', 'studentProfileId' => (int)$spFound['id']];
                    }
                }
            }

            $authRole = strtolower($authUser['role'] ?? '');
            $authUsername = strtolower(trim($authUser['username'] ?? ''));
            $authUserId = (int)($authUser['id'] ?? 0);
            $authProfileId = (int)($authUser['studentProfileId'] ?? 0);

            if ($authRole === 'student') {
                if ($authProfileId <= 0 && ($authUserId > 0 || $authUsername !== '')) {
                    $spLookup = $pdo->prepare('SELECT sp.id, sp.email, u.username FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.user_id = ? OR LOWER(u.username) = ? LIMIT 1');
                    $spLookup->execute([$authUserId, $authUsername]);
                    $spFound = $spLookup->fetch(PDO::FETCH_ASSOC);
                    if ($spFound) {
                        $authProfileId = (int)$spFound['id'];
                    }
                }
                $ownerUsername = strtolower(trim($fileRow['user_id'] ?? ''));
                $ownerStudentId = (int)($fileRow['student_id'] ?? 0);
                $isOwner = ($ownerUsername !== '' && ($ownerUsername === $authUsername || str_replace('.', '', $ownerUsername) === str_replace('.', '', $authUsername)))
                    || ($authProfileId > 0 && $ownerStudentId === $authProfileId)
                    || ($authUserId > 0 && $ownerStudentId === $authUserId);
                if (!$isOwner) {
                    http_response_code(403);
                    exit('Access denied.');
                }
            }

            $resolvedPath = $resolveUploadedFilePath((string)($fileRow['file_path'] ?? ''));
            if (!$resolvedPath) {
                http_response_code(404);
                exit('Uploaded file not found on disk.');
            }

            $mime = trim((string)($fileRow['file_type'] ?? ''));
            if ($mime === '' || $mime === 'application/octet-stream') {
                $ext = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
                $mimeMap = [
                    'pdf' => 'application/pdf',
                    'jpg' => 'image/jpeg',
                    'jpeg' => 'image/jpeg',
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    'gif' => 'image/gif'
                ];
                $mime = $mimeMap[$ext] ?? 'application/octet-stream';
            }

            header('Content-Type: ' . $mime);
            header('Content-Disposition: inline; filename="' . basename($fileRow['file_name'] ?: $resolvedPath) . '"');
            header('Content-Length: ' . filesize($resolvedPath));
            header('Cache-Control: private, max-age=60');
            while (ob_get_level()) { ob_end_clean(); }
            readfile($resolvedPath);
            exit;
        }

        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
        $username = trim($_GET['username'] ?? ($_GET['actorUsername'] ?? ''));
        $checkOnly = isset($_GET['check']) && ($_GET['check'] === '1' || $_GET['check'] === 'true');

        if (empty($username)) {
            $username = $sessionUser['username'] ?? '';
        }

        // 1. Resolve Student Profile (by sp.id, sp.user_id, username, email, full name, or lrn)
        $profile = null;
        if ($studentId > 0 || !empty($username)) {
            $cleanName = str_replace('.', ' ', $username);
            $cleanDotName = str_replace(' ', '.', $username);
            $pStmt = $pdo->prepare("
                SELECT sp.*, u.username, u.email as user_email
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                WHERE (sp.id = ? AND ? > 0)
                   OR (sp.user_id = ? AND ? > 0)
                   OR (LOWER(u.username) = LOWER(?) AND ? != '')
                   OR (LOWER(sp.email) = LOWER(?) AND ? != '')
                   OR (LOWER(u.email) = LOWER(?) AND ? != '')
                   OR (LOWER(sp.full_name) = LOWER(?) AND ? != '')
                   OR (LOWER(sp.full_name) = LOWER(?) AND ? != '')
                   OR (LOWER(REPLACE(sp.full_name, ' ', '.')) = LOWER(?) AND ? != '')
                   OR (sp.lrn = ? AND ? != '')
                ORDER BY 
                   (sp.id = ? AND ? > 0) DESC,
                   (u.username = ? AND ? != '') DESC,
                   (LOWER(sp.full_name) = LOWER(?) AND ? != '') DESC
                LIMIT 1
            ");
            $pStmt->execute([
                $studentId, $studentId,
                $studentId, $studentId,
                $username, $username,
                $username, $username,
                $username, $username,
                $username, $username,
                $cleanName, $cleanName,
                $cleanDotName, $cleanDotName,
                $username, $username,
                $studentId, $studentId,
                $username, $username,
                $cleanName, $cleanName
            ]);
            $profile = $pStmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$profile && $actorRole === 'student' && !empty($sessionUser['id'])) {
            $sessId = (int)$sessionUser['id'];
            $stStmt = $pdo->prepare("
                SELECT sp.*, u.username, u.email as user_email 
                FROM student_profiles sp 
                LEFT JOIN users u ON u.id = sp.user_id 
                WHERE sp.user_id = ? OR sp.id = ?
                LIMIT 1
            ");
            $stStmt->execute([$sessId, $sessId]);
            $profile = $stStmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$profile) {
            jsonError('Student profile not found.', 404);
        }

        $studentId = (int)$profile['id'];

        $studentUsername = $profile['username'] ?? ($profile['email'] ?? '');
        $studentFullName = $profile['full_name'] ?? '';

        // 2. DepEd Portfolio Activities (1-24)
        $actStmt = $pdo->prepare('SELECT * FROM portfolio_activities WHERE student_id = ? OR (username IS NOT NULL AND username != "" AND username = ?) ORDER BY activity_number ASC');
        $actStmt->execute([$studentId, $studentUsername]);
        $existingActs = $actStmt->fetchAll(PDO::FETCH_ASSOC);
        $actMap = [];
        foreach ($existingActs as $act) {
            $actMap[(int)$act['activity_number']] = $act;
        }

        $allActivities = [];
        $approvedActCount = 0;
        $submittedActCount = 0;
        $pendingActCount = 0;

        for ($actNum = 1; $actNum <= 24; $actNum++) {
            $act = $actMap[$actNum] ?? null;
            $status = $act['status'] ?? 'not_started';
            $title = (!empty($act['activity_title'])) ? $act['activity_title'] : (DEPED_ACTIVITIES[$actNum] ?? "Activity {$actNum}");

            if ($status === 'approved') {
                $approvedActCount++;
            } elseif ($status === 'submitted' || $status === 'reviewed') {
                $submittedActCount++;
                $pendingActCount++;
            }

            $allActivities[] = [
                'id'              => (int)($act['id'] ?? $actNum),
                'activityNumber'  => $actNum,
                'activityTitle'   => $title,
                'studentId'       => $studentId,
                'studentName'     => $studentFullName,
                'username'        => $studentUsername,
                'content'         => $act['content'] ?? '',
                'mediaUrls'       => (!empty($act['media_urls'])) ? json_decode($act['media_urls'], true) : [],
                'status'          => $status,
                'teacherRemarks'  => $act['teacher_remarks'] ?? '',
                'reviewedBy'      => $act['reviewed_by'] ?? null,
                'reviewedAt'      => $act['reviewed_at'] ?? null,
                'submittedAt'     => $act['submitted_at'] ?? null
            ];
        }

        // 3. Teacher Custom Activities & Submissions (scoped to student's assigned teacher & target group)
        $studentTrack = trim($profile['track'] ?? '');
        $studentStrand = trim($profile['strand'] ?? '');
        $studentSection = trim($profile['section'] ?? '');
        $profileTeacherId = (int)($profile['teacher_id'] ?? 0);
        $profileTeacherUsername = trim((string)($profile['teacher_username'] ?? ''));

        $tActSql = "
            SELECT ta.*, 
                   sub.id as submission_id, sub.status as submission_status, 
                   sub.answer_text, sub.teacher_feedback, sub.submitted_at, sub.reviewed_at
            FROM teacher_activities ta
            LEFT JOIN activity_submissions sub 
                   ON sub.activity_id = ta.id AND (sub.student_id = ? OR sub.student_username = ?)
            WHERE ta.status = 'active'
              AND (
                  ta.target_type = 'all'
                  OR ta.target_type IS NULL
                  OR (ta.target_type = 'strand' AND (ta.target_value = ? OR ta.target_value = ?))
                  OR (ta.target_type = 'section' AND ta.target_value = ?)
                  OR (ta.target_type = 'selected_students' AND (FIND_IN_SET(?, ta.target_value) OR FIND_IN_SET(?, ta.target_value) OR FIND_IN_SET(?, ta.target_value)))
              )
        ";
        $tActParams = [$studentId, $studentUsername, $studentTrack, $studentStrand, $studentSection, (string)$studentId, $studentUsername, $studentFullName];
        if ($profileTeacherId > 0 || $profileTeacherUsername !== '') {
            $tActSql .= " AND (ta.teacher_id = ? OR (ta.teacher_username IS NOT NULL AND LOWER(TRIM(ta.teacher_username)) = LOWER(TRIM(?))))";
            $tActParams[] = $profileTeacherId;
            $tActParams[] = $profileTeacherUsername;
        }
        $tActSql .= " ORDER BY ta.created_at DESC";

        $tActStmt = $pdo->prepare($tActSql);
        $tActStmt->execute($tActParams);
        $teacherActivities = $tActStmt->fetchAll(PDO::FETCH_ASSOC);

        // Attach uploaded photo attachments per submission_id
        $tSubIds = array_values(array_filter(array_map('intval', array_column($teacherActivities, 'submission_id'))));
        $tAttBySub = [];
        if (!empty($tSubIds)) {
            $ph = implode(',', array_fill(0, count($tSubIds), '?'));
            try {
                $attStmt = $pdo->prepare("SELECT id, submission_id, file_path, original_name, mime_type, file_size FROM activity_attachments WHERE submission_id IN ({$ph}) ORDER BY id ASC");
                $attStmt->execute($tSubIds);
                while ($attRow = $attStmt->fetch(PDO::FETCH_ASSOC)) {
                    $tAttBySub[(int)$attRow['submission_id']][] = [
                        'id'            => (int)$attRow['id'],
                        'file_path'     => $attRow['file_path'],
                        'original_name' => $attRow['original_name'],
                        'mime_type'     => $attRow['mime_type'],
                        'file_size'     => (int)$attRow['file_size'],
                    ];
                }
            } catch (Throwable $attErr) {}
        }
        foreach ($teacherActivities as &$taItem) {
            $sid = (int)($taItem['submission_id'] ?? 0);
            $taItem['attachments'] = $sid > 0 ? ($tAttBySub[$sid] ?? []) : [];
        }
        unset($taItem);

        $totalTeacherActsCount = count($teacherActivities);
        $approvedTeacherActsCount = count(array_filter($teacherActivities, fn($a) => strtolower($a['submission_status'] ?? '') === 'approved'));
        $submittedTeacherActsCount = count(array_filter($teacherActivities, fn($a) => in_array(strtolower($a['submission_status'] ?? ''), ['submitted', 'reviewed'], true)));
        $requiredTeacherActs = array_filter($teacherActivities, fn($a) => (bool)$a['required_for_clearance']);
        $approvedRequiredTeacherActs = array_filter($requiredTeacherActs, fn($a) => ($a['submission_status'] === 'approved'));

        // 4. Attendance & DTR (match all student identifiers and compute effective shift hours)
        $profileUserId = (int)($profile['user_id'] ?? 0);
        $profileEmail  = trim((string)($profile['email'] ?? ($profile['user_email'] ?? '')));
        $profileLrn    = trim((string)($profile['lrn'] ?? ''));

        ensureDtrEarlyLeaveColumns($pdo);
        $shiftsStmt = $pdo->prepare("
            SELECT id, shift_date, time_in, time_out, am_time_in, am_time_out, pm_time_in, pm_time_out,
                   total_duration, hours_rendered, status, supervisor_status, teacher_status, location_in, verification_method,
                   early_leave, early_leave_reason, remarks, remarks as notes
            FROM dtr_records
            WHERE (? > 0 AND student_id = ?)
               OR (? > 0 AND student_id = ?)
               OR (? != '' AND LOWER(TRIM(COALESCE(username, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND LOWER(TRIM(COALESCE(username, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND LOWER(TRIM(COALESCE(student_name, ''))) = LOWER(TRIM(?)))
               OR (? != '' AND lrn = ?)
            GROUP BY id
            ORDER BY shift_date ASC, id ASC
        ");
        $shiftsStmt->execute([
            $studentId, $studentId,
            $profileUserId, $profileUserId,
            $studentUsername, $studentUsername,
            $profileEmail, $profileEmail,
            $profile['full_name'] ?? '', $profile['full_name'] ?? '',
            $profileLrn, $profileLrn
        ]);
        $rawShifts = $shiftsStmt->fetchAll(PDO::FETCH_ASSOC);

        $shiftRecords = [];
        $totalHours = 0.0;
        $presentCount = 0;
        $lateCount = 0;
        $absentCount = 0;
        foreach ($rawShifts as $sr) {
            if (isWeekendAutoAbsentDtrRow($sr)) {
                continue;
            }
            $stLower = strtolower(trim((string)($sr['status'] ?? '')));
            $rawTIn = trim((string)($sr['time_in'] ?? ''));
            $rawTOut = trim((string)($sr['time_out'] ?? ''));
            $isPlaceholderIn = ($rawTIn === '' || $rawTIn === '00:00:00' || $rawTIn === '00:00');
            $isPlaceholderOut = ($rawTOut === '' || $rawTOut === '00:00:00' || $rawTOut === '00:00');
            $hasRealClockIn = !$isPlaceholderIn || !empty($sr['am_time_in']) || !empty($sr['pm_time_in']);
            $isAbsenceRow = in_array($stLower, ['absent', 'unexcused', 'excused', 'make-up duty', 'make-up completed'], true)
                || (!$hasRealClockIn && $stLower === 'approved');
            if ($isAbsenceRow || $isPlaceholderIn) {
                $sr['time_in'] = null;
            }
            if ($isAbsenceRow || $isPlaceholderOut) {
                $sr['time_out'] = null;
            }
            if ($isAbsenceRow && $stLower === 'approved') {
                $sr['status'] = 'Absent';
                $stLower = 'absent';
            }
            $effHrs = computeEffectiveDtrHours($sr);
            if (isVerifiedEarlyLeaveDtrRow($sr)) {
                $sr['total_duration'] = '8h 0m';
            }
            $sr['hours_rendered'] = number_format($effHrs, 2, '.', '');
            $sr['hoursRendered'] = $effHrs;
            $totalHours += $effHrs;
            if ($stLower === 'absent' || $stLower === 'unexcused') {
                $absentCount++;
            } elseif ($stLower === 'late') {
                $lateCount++;
            } else {
                $presentCount++;
            }
            $shiftRecords[] = $sr;
        }
        $totalHours = round($totalHours, 2);
        if ($totalHours <= 0 && !empty($profile['hours_rendered'])) {
            $totalHours = round((float)$profile['hours_rendered'], 2);
        }
        $attendance = [
            'total_days'    => count($shiftRecords),
            'total_hours'   => $totalHours,
            'present_count' => $presentCount,
            'late_count'    => $lateCount,
            'absent_count'  => $absentCount
        ];

        // 5. Evaluation & Final Grade
        $fgStmt = $pdo->prepare('SELECT * FROM final_grades WHERE student_id = ? ORDER BY updated_at DESC LIMIT 1');
        $fgStmt->execute([$studentId]);
        $finalGradeRow = $fgStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $teStmt = $pdo->prepare('SELECT * FROM teacher_evaluations WHERE student_id = ? ORDER BY updated_at DESC LIMIT 1');
        $teStmt->execute([$studentId]);
        $teacherEval = $teStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $seStmt = $pdo->prepare('SELECT * FROM supervisor_evaluations WHERE student_id = ? ORDER BY updated_at DESC LIMIT 1');
        $seStmt->execute([$studentId]);
        $supervisorEval = $seStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Fallback lookup in general evaluations table if specialized tables have no row yet
        if (!$supervisorEval || !$teacherEval) {
            try {
                $genEvalStmt = $pdo->prepare('SELECT * FROM evaluations WHERE student_id = ? OR username = ? OR student_name = ? ORDER BY updated_at DESC');
                $genEvalStmt->execute([$studentId, $studentUsername, $profile['full_name']]);
                foreach ($genEvalStmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                    $evRole = strtolower(trim($ev['evaluator_role'] ?? ''));
                    if (!$supervisorEval && ($evRole === 'supervisor' || !empty($ev['supervisor_score']))) {
                        $supervisorEval = [
                            'total_score' => $ev['supervisor_score'] ?? $ev['score'] ?? null,
                            'rating_60pct' => isset($ev['supervisor_score']) ? round(((float)$ev['supervisor_score']) * 0.6, 2) : null,
                            'comments' => $ev['comments'] ?? ($ev['remarks'] ?? ''),
                            'feedback_overall' => $ev['comments'] ?? ($ev['remarks'] ?? '')
                        ];
                    }
                    if (!$teacherEval && ($evRole === 'teacher' || $evRole === 'adviser' || !empty($ev['teacher_score']))) {
                        $teacherEval = [
                            'total_score' => $ev['teacher_score'] ?? $ev['score'] ?? null,
                            'rating_40pct' => isset($ev['teacher_score']) ? round(((float)$ev['teacher_score']) * 0.4, 2) : null,
                            'comments' => $ev['comments'] ?? ($ev['remarks'] ?? ''),
                            'feedback_overall' => $ev['comments'] ?? ($ev['remarks'] ?? '')
                        ];
                    }
                    if (!$finalGradeRow && !empty($ev['final_grade'])) {
                        $finalGradeRow = [
                            'final_grade' => $ev['final_grade'],
                            'supervisor_score' => $ev['supervisor_score'] ?? null,
                            'teacher_score' => $ev['teacher_score'] ?? null,
                            'remarks' => $ev['remarks'] ?? ($ev['comments'] ?? '')
                        ];
                    }
                }
            } catch (Throwable $evErr) {}
        }

        $finalGradeDisplay = 'Pending';
        if ($finalGradeRow && (float)$finalGradeRow['final_grade'] > 0) {
            $finalGradeDisplay = number_format((float)$finalGradeRow['final_grade'], 1);
        } elseif ($teacherEval && $supervisorEval) {
            $tScore = (float)($teacherEval['rating_40pct'] ?? 0);
            $sScore = (float)($supervisorEval['rating_60pct'] ?? 0);
            if ($tScore > 0 || $sScore > 0) {
                $finalGradeDisplay = number_format($tScore + $sScore, 1);
            }
        }

        // 6. Clearance Record
        $clrStmt = $pdo->prepare('SELECT * FROM portfolio_clearances WHERE student_id = ? LIMIT 1');
        $clrStmt->execute([$studentId]);
        $clearanceRow = $clrStmt->fetch(PDO::FETCH_ASSOC);
        $isCleared = !empty($clearanceRow) && $clearanceRow['status'] === 'cleared';

        // Checklist of 4 Core Graduation Clearance Requirements
        $reqActivitiesMet = ($approvedActCount === 24);
        $reqTeacherActsMet = (count($approvedRequiredTeacherActs) >= count($requiredTeacherActs));
        $reqHoursMet = ($totalHours >= 80.0 && $totalHours > 0);
        $reqGradeMet = ($finalGradeDisplay !== 'Pending' && (float)$finalGradeDisplay >= 75.0);

        $allRequirementsMet = $reqActivitiesMet && $reqTeacherActsMet && $reqHoursMet && $reqGradeMet;

        $clearanceChecklist = [
            [
                'id'       => 'deped_activities',
                'label'    => 'All 24 DepEd Immersion Activities Approved',
                'status'   => $reqActivitiesMet ? 'Completed' : 'Pending',
                'met'      => $reqActivitiesMet,
                'detail'   => "{$approvedActCount} of 24 activities officially approved"
            ],
            [
                'id'       => 'teacher_activities',
                'label'    => 'Required Teacher Activities Approved',
                'status'   => $reqTeacherActsMet ? 'Completed' : 'Pending',
                'met'      => $reqTeacherActsMet,
                'detail'   => count($requiredTeacherActs) > 0 ? (count($approvedRequiredTeacherActs) . ' of ' . count($requiredTeacherActs) . ' required approved') : 'No custom activities required'
            ],
            [
                'id'       => 'hours_completed',
                'label'    => 'DepEd 80-Hour Work Immersion Completed',
                'status'   => $reqHoursMet ? 'Completed' : 'Pending',
                'met'      => $reqHoursMet,
                'detail'   => "{$totalHours} hours rendered out of 80 hours required"
            ],
            [
                'id'       => 'evaluation_grade',
                'label'    => 'Immersion Evaluation Grade Recorded',
                'status'   => $reqGradeMet ? 'Completed' : 'Pending',
                'met'      => $reqGradeMet,
                'detail'   => $finalGradeDisplay !== 'Pending' ? "Final computed grade: {$finalGradeDisplay}" : 'Awaiting 60/40 teacher & supervisor evaluation'
            ]
        ];

        $missingRequirements = [];
        foreach ($clearanceChecklist as $item) {
            if (!$item['met']) {
                $missingRequirements[] = $item['label'];
            }
        }

        // 6. Reflection Essay
        $refStmt = $pdo->prepare('SELECT reflection_text FROM portfolio_reflections WHERE student_id = ? OR username = ? ORDER BY updated_at DESC LIMIT 1');
        $refStmt->execute([$studentId, $studentUsername]);
        $reflectionText = $refStmt->fetchColumn() ?: '';
        $refWords = !empty($reflectionText) ? str_word_count($reflectionText) : 0;

        // 7. Accomplishment Journals
        $jStmt = $pdo->prepare('
            SELECT id, journal_date, day_number, time_in, time_out, hours_rendered,
                   tasks_completed, skills_applied, problems_encountered, solutions_applied,
                   reflection, photo_attachments, supervisor_remarks, teacher_remarks, status
            FROM accomplishment_journals
            WHERE username = ? OR student_name = ?
            ORDER BY COALESCE(day_number, 999) ASC, journal_date ASC, id ASC
        ');
        $jStmt->execute([$studentUsername, $profile['full_name']]);
        $journalRows = $jStmt->fetchAll(PDO::FETCH_ASSOC);
        $mappedReports = array_map(function($j) {
            $photos = [];
            if (!empty($j['photo_attachments'])) {
                $decoded = json_decode($j['photo_attachments'], true);
                if (is_array($decoded)) $photos = $decoded;
            }
            return [
                'id' => (int)$j['id'],
                'date' => $j['journal_date'],
                'dayNumber' => !empty($j['day_number']) ? (int)$j['day_number'] : null,
                'timeIn' => $j['time_in'] ?? null,
                'timeOut' => $j['time_out'] ?? null,
                'hoursRendered' => isset($j['hours_rendered']) ? (float)$j['hours_rendered'] : null,
                'tasksCompleted' => $j['tasks_completed'] ?? '',
                'skillsLearned' => $j['skills_applied'] ?? '',
                'problemsEncountered' => $j['problems_encountered'] ?? '',
                'solutionsApplied' => $j['solutions_applied'] ?? '',
                'reflection' => $j['reflection'] ?? '',
                'photoAttachments' => $photos,
                'supervisorRemarks' => $j['supervisor_remarks'] ?? '',
                'teacherRemarks' => $j['teacher_remarks'] ?? '',
                'status' => $j['status'] ?? 'submitted'
            ];
        }, $journalRows);

        // 8. Student Information Sheet (match by student_id or exact student full name)
        $sisStmt = $pdo->prepare("SELECT * FROM student_information_sheets WHERE student_id = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) ORDER BY (student_id = ?) DESC, id DESC LIMIT 1");
        $sisStmt->execute([$studentId, $studentFullName, $studentId]);
        $infoSheet = $sisStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Demographic fallbacks from student_profiles if SIS fields are empty
        if (empty($infoSheet['name'])) $infoSheet['name'] = $profile['full_name'] ?? '';
        if (empty($infoSheet['date_of_birth']) && !empty($profile['dob'])) $infoSheet['date_of_birth'] = $profile['dob'];
        if (empty($infoSheet['place_of_birth']) && !empty($profile['place_of_birth'])) $infoSheet['place_of_birth'] = $profile['place_of_birth'];
        if (empty($infoSheet['permanent_address']) && !empty($profile['address'])) $infoSheet['permanent_address'] = $profile['address'];
        if (empty($infoSheet['email_address']) && !empty($profile['email'])) $infoSheet['email_address'] = $profile['email'];
        if (empty($infoSheet['cellphone_number']) && !empty($profile['contact_number'])) $infoSheet['cellphone_number'] = $profile['contact_number'];
        if (empty($infoSheet['guardian_name']) && !empty($profile['guardian'])) $infoSheet['guardian_name'] = $profile['guardian'];
        if (empty($infoSheet['age']) && !empty($profile['age'])) $infoSheet['age'] = $profile['age'];
        if (empty($infoSheet['sex']) && !empty($profile['gender'])) $infoSheet['sex'] = $profile['gender'];
        if (empty($infoSheet['civil_status']) && !empty($profile['civil_status'])) $infoSheet['civil_status'] = $profile['civil_status'];

        // Resolve face/profile photo fallback from student_faces if missing on student_profiles
        $resolvedFacePhoto = $profile['face_photo'] ?? null;
        $resolvedProfilePhoto = $profile['photo'] ?? null;
        if (empty($resolvedFacePhoto) && empty($resolvedProfilePhoto)) {
            try {
                $sfStmt = $pdo->prepare("SELECT face_photo FROM student_faces WHERE student_id = ? OR (username IS NOT NULL AND username = ?) ORDER BY id DESC LIMIT 1");
                $sfStmt->execute([$studentId, $studentUsername]);
                $sfPhoto = $sfStmt->fetchColumn();
                if (!empty($sfPhoto)) {
                    $resolvedFacePhoto = $sfPhoto;
                }
            } catch (Throwable $sfErr) {}
        }

        // 9. Partner & Supervisor Information
        $partnerStmt = $pdo->prepare("SELECT * FROM partners WHERE id = ? OR LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1");
        $partnerStmt->execute([(int)($profile['partner_id'] ?? 0), $profile['company_assignment'] ?? '']);
        $partnerRow = $partnerStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $resolvedCompanyName = trim((string)($profile['company_assignment'] ?? '')) ?: trim((string)($partnerRow['company_name'] ?? ''));
        $resolvedSupervisorName = trim((string)($profile['supervisor_name'] ?? '')) ?: trim((string)($partnerRow['contact_person'] ?? ''));
        $resolvedTeacherName = trim((string)($profile['teacher_name'] ?? ''));

        // 10. Compliance Documents (Requirements & Documents uploaded files)
        $profileUserId = (int)($profile['user_id'] ?? 0);
        $profileEmail = trim((string)($profile['email'] ?? ($profile['user_email'] ?? '')));
        $cleanFullName = trim((string)($profile['full_name'] ?? ''));
        $cleanDotName = str_replace(' ', '.', strtolower($cleanFullName));
        $docStmt = $pdo->prepare("
            SELECT id, category, document_name, file_name, file_type, file_path, status, uploaded_at
            FROM files
            WHERE student_id = ?
               OR (student_id = ? AND ? > 0)
               OR (user_id = ? AND ? != '')
               OR (user_id = ? AND ? != '')
               OR (user_id = ? AND ? != '')
               OR (LOWER(user_id) = LOWER(?) AND ? != '')
            ORDER BY uploaded_at DESC, id DESC
        ");
        $docStmt->execute([
            $studentId,
            $profileUserId, $profileUserId,
            $studentUsername, $studentUsername,
            $cleanDotName, $cleanDotName,
            $profileEmail, $profileEmail,
            $cleanFullName, $cleanFullName
        ]);
        $rawDocFiles = $docStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $docFiles = array_map(function($f) use ($resolveUploadedFilePath, $studentUsername) {
            $rawPath = (string)($f['file_path'] ?? '');
            $resolved = $resolveUploadedFilePath($rawPath);
            $relPath = '';
            if (preg_match('#(?:^|[\\\\/])(uploads[\\\\/].+)$#i', $rawPath, $m)) {
                $relPath = str_replace('\\', '/', $m[1]);
            }
            return [
                'id' => (int)$f['id'],
                'category' => $f['category'] ?? 'Requirements',
                'document_name' => $f['document_name'] ?? '',
                'documentName' => $f['document_name'] ?? '',
                'file_name' => $f['file_name'] ?? '',
                'fileName' => $f['file_name'] ?? '',
                'file_type' => $f['file_type'] ?? '',
                'fileType' => $f['file_type'] ?? '',
                'file_path' => $rawPath,
                'relativePath' => $relPath,
                'downloadUrl' => 'api/portfolio.php?action=get_file&id=' . (int)$f['id'] . '&username=' . urlencode($studentUsername),
                'fileExists' => $resolved !== null,
                'status' => $f['status'] ?? 'pending',
                'uploaded_at' => $f['uploaded_at'] ?? null
            ];
        }, $rawDocFiles);

        // If action is download_pdf, generate and stream the official 45-page DepEd PDF
        $reqAction = strtolower(trim($_GET['action'] ?? ''));
        if ($reqAction === 'download_pdf' || $reqAction === 'download') {
            $pdfPayload = [
                'profile' => [
                    'id'             => (int)$profile['id'],
                    'fullName'       => $profile['full_name'] ?? '',
                    'full_name'      => $profile['full_name'] ?? '',
                    'lrn'            => $profile['lrn'] ?? '',
                    'strand'         => $profile['strand'] ?? ($profile['track'] ?? 'TVL - ICT'),
                    'track'          => $profile['track'] ?? 'TVL',
                    'grade'          => $profile['grade_level'] ?? ($profile['grade'] ?? '12'),
                    'section'        => $profile['section'] ?? '',
                    'company'        => $profile['company_assignment'] ?? ($partnerRow['company_name'] ?? ($partnerRow['name'] ?? '')),
                    'company_assignment' => $profile['company_assignment'] ?? ($partnerRow['company_name'] ?? ($partnerRow['name'] ?? '')),
                    'teacherName'    => $profile['teacher_name'] ?? '',
                    'supervisorName' => $profile['supervisor_name'] ?? ($partnerRow['supervisor_name'] ?? ($partnerRow['contact_person'] ?? '')),
                    'schoolYear'     => $profile['school_year'] ?? '2026-2027',
                    'face_photo'     => $profile['face_photo'] ?? null,
                    'photo'          => $profile['photo'] ?? null,
                    'email'          => $profile['email'] ?? '',
                    'dob'            => $profile['dob'] ?? null,
                    'place_of_birth' => $profile['place_of_birth'] ?? null,
                    'address'        => $profile['address'] ?? null,
                    'contact_number' => $profile['contact_number'] ?? null,
                    'guardian'       => $profile['guardian'] ?? null
                ],
                'infoSheet' => $infoSheet,
                'assignment' => [
                    'partnerName'    => $profile['company_assignment'] ?? ($partnerRow['company_name'] ?? ($partnerRow['name'] ?? '')),
                    'companyAddress' => $partnerRow['worksite_address'] ?? ($partnerRow['address'] ?? ''),
                    'supervisorName' => $profile['supervisor_name'] ?? ($partnerRow['supervisor_name'] ?? ($partnerRow['contact_person'] ?? '')),
                    'teacherName'    => $profile['teacher_name'] ?? ''
                ],
                'activities' => $allActivities,
                'accomplishments' => ['reports' => $mappedReports],
                'attendance' => [
                    'totalHours' => $totalHours,
                    'shifts'     => $shiftRecords
                ],
                'reflection' => [
                    'text' => $reflectionText
                ],
                'documents' => $docFiles
            ];

            $tmpJson = tempnam(sys_get_temp_dir(), 'deped_portfolio_') . '.json';
            file_put_contents($tmpJson, json_encode($pdfPayload));

            $pyScript = __DIR__ . '/scripts/generate_official_portfolio_pdf.py';
            $cmd = 'python ' . escapeshellarg($pyScript) . ' --json ' . escapeshellarg($tmpJson);
            exec($cmd, $pyOut, $pyRet);
            @unlink($tmpJson);

            $pdfPath = null;
            if ($pyRet === 0 && !empty($pyOut)) {
                $cand = trim(end($pyOut));
                if (file_exists($cand)) {
                    $pdfPath = $cand;
                }
            }
            if (!$pdfPath || !file_exists($pdfPath)) {
                $fallback = __DIR__ . '/storage/templates/PORTFOLIO-2025.pdf';
                if (file_exists($fallback)) {
                    $pdfPath = $fallback;
                }
            }

            if ($pdfPath && file_exists($pdfPath)) {
                $cleanName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $studentFullName ?: 'Student');
                $downloadName = "DepEd_Work_Immersion_Portfolio_{$cleanName}.pdf";
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . $downloadName . '"');
                header('Content-Length: ' . filesize($pdfPath));
                header('Cache-Control: private, max-age=0, must-revalidate');
                header('Pragma: public');
                while (ob_get_level()) { ob_end_clean(); }
                readfile($pdfPath);
                exit;
            } else {
                jsonError('Unable to generate or locate official portfolio PDF template.', 500);
            }
        }

        jsonSuccess([
            'profile' => [
                'id'              => (int)$profile['id'],
                'fullName'        => $profile['full_name'] ?? '',
                'full_name'       => $profile['full_name'] ?? '',
                'lrn'             => $profile['lrn'] ?? '',
                'strand'          => $profile['strand'] ?? ($profile['track'] ?? ''),
                'track'           => $profile['track'] ?? '',
                'grade'           => $profile['grade_level'] ?? ($profile['grade'] ?? '12'),
                'section'         => $profile['section'] ?? '',
                'company'         => $resolvedCompanyName,
                'company_assignment' => $resolvedCompanyName,
                'teacherName'     => $resolvedTeacherName,
                'monitorName'     => $profile['monitor_name'] ?? '',
                'supervisorName'  => $resolvedSupervisorName,
                'schoolYear'      => $profile['school_year'] ?? '2025-2026',
                'semester'        => $profile['semester'] ?? '',
                'facePhoto'       => $resolvedFacePhoto,
                'face_photo'      => $resolvedFacePhoto,
                'photo'           => $resolvedProfilePhoto,
                'email'           => $profileEmail,
                'dob'             => $profile['dob'] ?? null,
                'age'             => $profile['age'] ?? null,
                'gender'          => $profile['gender'] ?? null,
                'civil_status'    => $profile['civil_status'] ?? null,
                'place_of_birth'  => $profile['place_of_birth'] ?? null,
                'address'         => $profile['address'] ?? null,
                'contact_number'  => $profile['contact_number'] ?? null,
                'guardian'        => $profile['guardian'] ?? null,
                'guardian_contact'=> $profile['guardian_contact'] ?? null,
                'jobTitle'        => $profile['job_title'] ?? null,
                'jobDescription'  => $profile['job_description'] ?? null,
                'username'        => $studentUsername
            ],
            'infoSheet' => $infoSheet,
            'assignment' => [
                'partnerName'    => $resolvedCompanyName,
                'industrySector' => $partnerRow['industry_sector'] ?? '',
                'companyAddress' => $partnerRow['address'] ?? 'Tagoloan, Misamis Oriental',
                'supervisorName' => $resolvedSupervisorName,
                'contactPerson'  => $partnerRow['contact_person'] ?? '',
                'teacherName'    => $resolvedTeacherName,
                'monitorName'    => $profile['monitor_name'] ?? ''
            ],
            'documents' => $docFiles,
            'teacherEvaluation'    => $teacherEval,
            'supervisorEvaluation' => $supervisorEval,
            'finalGrade'           => $finalGradeRow,
            'summary' => [
                'portfolioPercent'     => $totalTeacherActsCount > 0 ? round(($approvedTeacherActsCount / $totalTeacherActsCount) * 100) : 0,
                'approvedActivities'   => $approvedTeacherActsCount,
                'totalActivities'      => $totalTeacherActsCount,
                'hoursCompleted'       => $totalHours,
                'requiredHours'        => 80,
                'hoursRemaining'       => max(0, 80 - $totalHours),
                'activitiesSubmitted'  => $approvedTeacherActsCount + $submittedTeacherActsCount,
                'activitiesPending'    => $submittedTeacherActsCount,
                'evaluationGrade'      => $finalGradeDisplay,
                'isCleared'            => $isCleared
            ],
            'activities'         => $allActivities,
            'teacherActivities'  => $teacherActivities,
            'accomplishments'    => [
                'daysRecorded' => count($mappedReports),
                'maxDays'      => 10,
                'reports'      => $mappedReports
            ],
            'attendance' => [
                'totalHours'   => $totalHours,
                'totalDays'    => (int)$attendance['total_days'],
                'presentCount' => (int)$attendance['present_count'],
                'lateCount'    => (int)$attendance['late_count'],
                'absentCount'  => (int)$attendance['absent_count'],
                'shifts'       => $shiftRecords
            ],
            'reflection' => [
                'text'         => $reflectionText,
                'wordCount'    => $refWords,
                'isComplete'   => $refWords >= 100,
                'isLocked'     => false,
                'hoursRendered'=> $totalHours,
                'requiredHours'=> 80
            ],
            'clearance' => [
                'isCleared'            => $isCleared,
                'clearedAt'            => $clearanceRow['cleared_at'] ?? null,
                'clearedBy'            => $clearanceRow['cleared_by'] ?? null,
                'teacherRemarks'       => $clearanceRow['teacher_remarks'] ?? '',
                'canGrantClearance'    => $allRequirementsMet,
                'checklist'            => $clearanceChecklist,
                'missingRequirements'  => $missingRequirements
            ]
        ]);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $action = trim($input['action'] ?? 'grant_clearance');

        // Handle student saving reflection essay
        if ($action === 'save_reflection') {
            $reflectionText = trim($input['reflectionText'] ?? ($input['reflection_text'] ?? ($input['content'] ?? '')));
            if (empty($reflectionText)) {
                jsonError('Reflection text cannot be empty.', 400);
            }

            $reqStuUsername = trim($input['username'] ?? '');
            $reqStuId = (int)($input['student_id'] ?? ($input['studentId'] ?? 0));
            $targetUsername = (!empty($reqStuUsername) && $reqStuUsername !== 'student') ? $reqStuUsername : trim($sessionUser['username'] ?? '');
            $targetId = ($reqStuId > 0) ? $reqStuId : (int)($sessionUser['studentProfileId'] ?? ($sessionUser['id'] ?? 0));

            $spData = null;
            if (!empty($targetUsername) || $targetId > 0) {
                $spSt = $pdo->prepare('
                    SELECT sp.id, sp.full_name, sp.email, u.username 
                    FROM student_profiles sp 
                    LEFT JOIN users u ON u.id = sp.user_id 
                    WHERE sp.id = ? 
                       OR sp.user_id = ? 
                       OR (u.username = ? AND ? != "") 
                       OR (sp.email = ? AND ? != "") 
                    ORDER BY (u.username = ? AND ? != "") DESC, (sp.id = ?) DESC, (sp.user_id = ?) DESC
                    LIMIT 1
                ');
                $spSt->execute([$targetId, $targetId, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetId, $targetId]);
                $spData = $spSt->fetch(PDO::FETCH_ASSOC);
            }

            if ($spData) {
                $stuId = (int)$spData['id'];
                $stuUsername = $spData['username'] ?: ($targetUsername ?: $spData['email']);
            } else {
                $stuId = $targetId > 0 ? $targetId : 1;
                $stuUsername = !empty($targetUsername) ? $targetUsername : 'student';
            }

            // Enforce 80 hours rule using complete student identity match
            $completedHours = $spData
                ? getSingleStudentRenderedHours($pdo, $spData)
                : getSingleStudentRenderedHours($pdo, ['id' => $stuId, 'username' => $stuUsername]);
            if (!in_array($actorRole, ['admin', 'teacher'], true) && $completedHours < 80.0) {
                $roundedHours = round($completedHours, 2);
                jsonError("My Reflection is locked until you have rendered at least 80 immersion hours ({$roundedHours} / 80 hours completed).", 403);
            }

            $stmt = $pdo->prepare("
                INSERT INTO portfolio_reflections (student_id, username, reflection_text, school_year, semester)
                VALUES (?, ?, ?, '2026-2027', '1st Semester')
                ON DUPLICATE KEY UPDATE reflection_text = VALUES(reflection_text), updated_at = CURRENT_TIMESTAMP
            ");
            $stmt->execute([$stuId, $stuUsername, $reflectionText]);

            logAudit($pdo, $stuUsername, $sessionUser['id'] ?? null, 'Saved Portfolio Reflection', 'portfolio_reflections', $stuId);

            jsonSuccess([
                'success' => true,
                'message' => 'Reflection essay saved successfully!',
                'reflectionText' => $reflectionText,
                'wordCount' => str_word_count($reflectionText)
            ]);
        }

        // Handle student saving, submitting, or unsubmitting DepEd portfolio activities
        if ($action === 'save_activity_draft' || $action === 'submit_activity' || $action === 'unsubmit_activity') {
            $actNum = (int)($input['activityNumber'] ?? ($input['activity_number'] ?? 0));
            $content = trim($input['content'] ?? '');
            if ($actNum < 1 || $actNum > 24) {
                jsonError('Valid activity number (1-24) is required.', 400);
            }

            // Identify student: prioritize request payload if passed from student client
            $reqStuUsername = trim($input['username'] ?? '');
            $reqStuId = (int)($input['student_id'] ?? ($input['studentId'] ?? 0));
            $sessionUsername = trim($sessionUser['username'] ?? '');
            $sessionProfileId = (int)($sessionUser['studentProfileId'] ?? 0);
            $sessionUserId = (int)($sessionUser['id'] ?? 0);

            $targetUsername = (!empty($reqStuUsername) && $reqStuUsername !== 'student') ? $reqStuUsername : $sessionUsername;
            $targetId = ($reqStuId > 0) ? $reqStuId : ($sessionProfileId ?: $sessionUserId);

            $spData = null;
            if (!empty($targetUsername) || $targetId > 0) {
                $spSt = $pdo->prepare('
                    SELECT sp.id, sp.full_name, sp.email, u.username 
                    FROM student_profiles sp 
                    LEFT JOIN users u ON u.id = sp.user_id 
                    WHERE sp.id = ? 
                       OR sp.user_id = ? 
                       OR (u.username = ? AND ? != "") 
                       OR (sp.email = ? AND ? != "") 
                    ORDER BY (u.username = ? AND ? != "") DESC, (sp.id = ?) DESC, (sp.user_id = ?) DESC
                    LIMIT 1
                ');
                $spSt->execute([$targetId, $targetId, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetUsername, $targetId, $targetId]);
                $spData = $spSt->fetch(PDO::FETCH_ASSOC);
            }

            if ($spData) {
                $stuId = (int)$spData['id'];
                $stuName = $spData['full_name'];
                $stuUsername = $spData['username'] ?: ($targetUsername ?: $spData['email']);
            } else {
                $stuId = $targetId > 0 ? $targetId : 20;
                $stuName = $input['studentName'] ?? ($sessionUser['displayName'] ?? 'Student Intern');
                $stuUsername = !empty($targetUsername) ? $targetUsername : 'student';
            }

            $curActStmt = $pdo->prepare("SELECT id, status, content FROM portfolio_activities WHERE activity_number = ? AND student_id = ? LIMIT 1");
            $curActStmt->execute([$actNum, $stuId]);
            $curActRow = $curActStmt->fetch(PDO::FETCH_ASSOC);
            $curActStatus = strtolower(trim((string)($curActRow['status'] ?? '')));

            if ($action === 'unsubmit_activity') {
                if (!$curActRow) {
                    jsonError('No submitted activity found to unsubmit.', 404);
                }
                if ($curActStatus === 'approved') {
                    jsonError('This activity has already been approved and cannot be unsubmitted.', 400);
                }
                if (!in_array($curActStatus, ['submitted', 'reviewed'], true)) {
                    jsonError('Only submitted activities can be unsubmitted.', 400);
                }

                $pdo->prepare("UPDATE portfolio_activities SET status = 'draft', submitted_at = NULL, updated_at = NOW() WHERE id = ?")
                    ->execute([(int)$curActRow['id']]);

                if ($actNum >= 11 && $actNum <= 20) {
                    $dayNum = $actNum - 10;
                    try {
                        $pdo->prepare("UPDATE accomplishment_journals SET status = 'draft', updated_at = NOW() WHERE (username = ? OR student_name = ?) AND day_number = ? AND status != 'approved'")
                            ->execute([$stuUsername, $stuName, $dayNum]);
                    } catch (Throwable $je) {}
                }

                jsonSuccess([
                    'success' => true,
                    'message' => "Activity #{$actNum} unsubmitted. You can now edit and submit again.",
                    'activityNumber' => $actNum,
                    'status' => 'draft',
                    'content' => (string)($curActRow['content'] ?? '')
                ]);
            }

            if ($curActStatus === 'approved') {
                jsonError('This activity has already been approved and cannot be modified.', 400);
            }
            if (in_array($curActStatus, ['submitted', 'reviewed'], true)) {
                jsonError('This activity is already submitted. Unsubmit it first before making changes.', 400);
            }

            $newStatus = ($action === 'submit_activity') ? 'submitted' : 'draft';
            $actTitle = DEPED_ACTIVITIES[$actNum] ?? "Activity {$actNum}";

            $insStmt = $pdo->prepare("
                INSERT INTO portfolio_activities (
                    activity_number, activity_title, student_id, student_name, username, 
                    content, status, submitted_at, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, 
                    ?, ?, IF(? = 'submitted', NOW(), NULL), NOW()
                )
                ON DUPLICATE KEY UPDATE 
                    student_name = VALUES(student_name),
                    username = VALUES(username),
                    content = VALUES(content),
                    status = VALUES(status),
                    submitted_at = IF(VALUES(status) = 'submitted', NOW(), submitted_at),
                    updated_at = NOW()
            ");
            $insStmt->execute([
                $actNum, $actTitle, $stuId, $stuName, $stuUsername,
                $content, $newStatus, $newStatus
            ]);

            // Sync DepEd Accomplishment activities (11 to 20 = Days 1 to 10) to accomplishment_journals
            if ($actNum >= 11 && $actNum <= 20) {
                $dayNum = $actNum - 10;
                try {
                    $chkJ = $pdo->prepare("SELECT id FROM accomplishment_journals WHERE (username = ? OR student_name = ?) AND day_number = ? LIMIT 1");
                    $chkJ->execute([$stuUsername, $stuName, $dayNum]);
                    $existingJ = $chkJ->fetch(PDO::FETCH_ASSOC);
                    if ($existingJ) {
                        $updJ = $pdo->prepare("UPDATE accomplishment_journals SET tasks_completed = ?, status = ?, updated_at = NOW() WHERE id = ?");
                        $updJ->execute([$content, $newStatus, $existingJ['id']]);
                    } else {
                        $jDate = date('Y-m-d');
                        $insJ = $pdo->prepare("
                            INSERT INTO accomplishment_journals 
                            (student_name, username, company_name, journal_date, day_number, time_in, time_out, hours_rendered, tasks_completed, status, created_at, updated_at)
                            VALUES (?, ?, 'Host Company', ?, ?, '08:00:00', '17:00:00', 8.0, ?, ?, NOW(), NOW())
                        ");
                        $insJ->execute([$stuName, $stuUsername, $jDate, $dayNum, $content, $newStatus]);
                    }
                } catch (Throwable $je) {}
            }

            jsonSuccess([
                'success' => true,
                'message' => $newStatus === 'submitted' ? "Activity #{$actNum} submitted for teacher review." : "Activity #{$actNum} draft saved.",
                'activityNumber' => $actNum,
                'status' => $newStatus,
                'content' => $content
            ]);
        }

        // Teacher / Admin Graduation Clearance action
        if ($actorRole !== 'teacher' && $actorRole !== 'admin') {
            jsonError('Unauthorized. Only Teachers and Admins can grant clearance.', 403);
        }

        $studentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
        $teacherRemarks = trim($input['teacherRemarks'] ?? ($input['remarks'] ?? ''));

        if ($studentId <= 0) {
            jsonError('Student ID is required.', 400);
        }

        // Fetch student profile
        $pStmt = $pdo->prepare('SELECT sp.id, sp.full_name, sp.email, u.username FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE sp.id = ? OR sp.user_id = ? LIMIT 1');
        $pStmt->execute([$studentId, $studentId]);
        $student = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            jsonError('Student not found.', 404);
        }

        if ($action === 'grant_clearance' || $action === 'complete_immersion' || $action === 'mark_immersion_completed') {
            // 7-Point Mandatory Immersion Completion Verification
            
            // 1. All required documents submitted and approved
            $requiredDocs = [
                'application-letter', 'resume', 'barangay-clearance', 'police-clearance',
                'mayors-clearance', 'medical-certificate', 'parent-consent'
            ];
            $fStmt = $pdo->prepare("SELECT document_name, status FROM files WHERE student_id = ? OR user_id = ? OR user_id = ?");
            $fStmt->execute([$studentId, $student['username'] ?? '', $student['email'] ?? '']);
            $userFiles = $fStmt->fetchAll(PDO::FETCH_ASSOC);
            $approvedDocsMap = [];
            foreach ($userFiles as $f) {
                if ($f['status'] === 'approved') {
                    $approvedDocsMap[strtolower(preg_replace('/[^a-z0-9]/i', '', $f['document_name']))] = true;
                }
            }
            $docsApprovedCount = 0;
            $missingDocs = [];
            foreach ($requiredDocs as $rd) {
                $cleanKey = strtolower(preg_replace('/[^a-z0-9]/i', '', $rd));
                if (!empty($approvedDocsMap[$cleanKey])) {
                    $docsApprovedCount++;
                } else {
                    $missingDocs[] = ucwords(str_replace('-', ' ', $rd));
                }
            }
            $req1Met = ($docsApprovedCount >= count($requiredDocs));

            // 2. 80 DTR hours completed across non-absent shifts
            $hours = getSingleStudentRenderedHours($pdo, $student);
            $req2Met = ($hours >= 80.0);

            // 3. Daily learning journals submitted
            $jStmt = $pdo->prepare('SELECT COUNT(*) FROM accomplishment_journals WHERE (username = ? OR student_name = ?) AND status IN ("submitted", "approved")');
            $jStmt->execute([$student['username'] ?? '', $student['full_name']]);
            $journalCount = (int)$jStmt->fetchColumn();
            $req3Met = ($journalCount >= 1);

            // 4. Final reflection submitted
            $refStmt = $pdo->prepare('SELECT COUNT(*) FROM portfolio_reflections WHERE (student_id = ? OR username = ?) AND LENGTH(TRIM(reflection_text)) > 0');
            $refStmt->execute([$studentId, $student['username'] ?? '']);
            $reflectionCount = (int)$refStmt->fetchColumn();
            $req4Met = ($reflectionCount >= 1);

            // 5. Supervisor evaluation submitted (score > 0 and status = submitted)
            $seStmt = $pdo->prepare('SELECT total_score, rating_60pct, status FROM supervisor_evaluations WHERE student_id = ? ORDER BY id DESC LIMIT 1');
            $seStmt->execute([$studentId]);
            $seRow = $seStmt->fetch(PDO::FETCH_ASSOC);
            $req5Met = (!empty($seRow) && (float)($seRow['total_score'] ?? 0) > 0 && ($seRow['status'] ?? '') === 'submitted');

            // 6. Teacher evaluation submitted (score > 0 and status = submitted)
            $teStmt = $pdo->prepare('SELECT total_score, rating_40pct, status FROM teacher_evaluations WHERE student_id = ? ORDER BY id DESC LIMIT 1');
            $teStmt->execute([$studentId]);
            $teRow = $teStmt->fetch(PDO::FETCH_ASSOC);
            $req6Met = (!empty($teRow) && (float)($teRow['total_score'] ?? 0) > 0 && ($teRow['status'] ?? '') === 'submitted');

            // 7. Final grade computed and finalized
            $fgStmt = $pdo->prepare('SELECT final_grade, is_finalized FROM final_grades WHERE student_id = ? ORDER BY id DESC LIMIT 1');
            $fgStmt->execute([$studentId]);
            $fgRow = $fgStmt->fetch(PDO::FETCH_ASSOC);
            $req7Met = (!empty($fgRow) && (float)($fgRow['final_grade'] ?? 0) > 0 && (!empty($fgRow['is_finalized']) || ($req5Met && $req6Met)));

            $checklist = [
                [
                    'requirement' => count($requiredDocs) . ' Required Documents Approved',
                    'status' => $req1Met ? 'Completed' : 'Pending',
                    'detail' => "{$docsApprovedCount} of " . count($requiredDocs) . " approved" . (!empty($missingDocs) ? " (Missing: " . implode(', ', array_slice($missingDocs, 0, 3)) . ")" : "")
                ],
                [
                    'requirement' => '80 DTR Immersion Hours Rendered',
                    'status' => $req2Met ? 'Completed' : 'Pending',
                    'detail' => "{$hours} of 80 hours rendered"
                ],
                [
                    'requirement' => 'Daily Learning Journals Submitted',
                    'status' => $req3Met ? 'Completed' : 'Pending',
                    'detail' => "{$journalCount} journals submitted"
                ],
                [
                    'requirement' => 'Immersion Reflection Essay Submitted',
                    'status' => $req4Met ? 'Completed' : 'Pending',
                    'detail' => $req4Met ? 'Reflection essay on file' : 'Reflection essay pending'
                ],
                [
                    'requirement' => 'Industry Supervisor Appraisal (60%)',
                    'status' => $req5Met ? 'Completed' : 'Pending',
                    'detail' => $req5Met ? "Evaluated (Score: {$seRow['total_score']})" : 'Pending supervisor evaluation'
                ],
                [
                    'requirement' => 'Teacher Appraisal (40%)',
                    'status' => $req6Met ? 'Completed' : 'Pending',
                    'detail' => $req6Met ? "Evaluated (Score: {$teRow['total_score']})" : 'Pending teacher evaluation'
                ],
                [
                    'requirement' => 'Final Immersion Grade Finalized',
                    'status' => $req7Met ? 'Completed' : 'Pending',
                    'detail' => $req7Met ? "Final Grade: {$fgRow['final_grade']} (Finalized)" : 'Pending grade computation'
                ]
            ];

            $missingRequirements = [];
            foreach ($checklist as $item) {
                if ($item['status'] !== 'Completed') {
                    $missingRequirements[] = "{$item['requirement']} - {$item['detail']}";
                }
            }

            if (!empty($missingRequirements)) {
                jsonError("Cannot complete Work Immersion: Student has unfulfilled requirements.", 400, [
                    'completed' => false,
                    'allRequirementsMet' => false,
                    'missingRequirements' => $missingRequirements,
                    'checklist' => $checklist
                ]);
            }

            // All 7 requirements met: Mark completion in student_profiles
            $pdo->prepare("UPDATE student_profiles SET placement_status = 'completed', enrollment_status = 'completed' WHERE id = ?")->execute([$studentId]);

            // Insert or update clearance
            $stmt = $pdo->prepare("
                INSERT INTO portfolio_clearances (student_id, student_name, username, cleared_by, cleared_by_id, teacher_remarks, status, cleared_at)
                VALUES (?, ?, ?, ?, ?, ?, 'cleared', NOW())
                ON DUPLICATE KEY UPDATE 
                    cleared_by = VALUES(cleared_by),
                    cleared_by_id = VALUES(cleared_by_id),
                    teacher_remarks = VALUES(teacher_remarks),
                    status = 'cleared',
                    cleared_at = NOW()
            ");
            $teacherName = $sessionUser['displayName'] ?? ($sessionUser['username'] ?? 'Work Immersion Teacher');
            $teacherId = $sessionUser['id'] ?? null;
            $stmt->execute([$studentId, $student['full_name'], $student['username'] ?? '', $teacherName, $teacherId, $teacherRemarks]);

            logAudit($pdo, $sessionUser['username'] ?? 'teacher', $sessionUser['id'] ?? null, "Completed Work Immersion for {$student['full_name']}", 'portfolio', $studentId);

            jsonSuccess([
                'success' => true,
                'completed' => true,
                'allRequirementsMet' => true,
                'message' => "Work Immersion successfully completed and clearance granted for {$student['full_name']}.",
                'clearedAt' => date('Y-m-d H:i:s'),
                'clearedBy' => $teacherName,
                'checklist' => $checklist
            ]);
        }

        if ($action === 'revoke_clearance') {
            $stmt = $pdo->prepare("UPDATE portfolio_clearances SET status = 'revoked' WHERE student_id = ?");
            $stmt->execute([$studentId]);

            logAudit($pdo, $sessionUser['username'] ?? 'teacher', $sessionUser['id'] ?? null, "Revoked clearance for {$student['full_name']}", 'portfolio', $studentId);

            jsonSuccess(['success' => true, 'message' => 'Clearance revoked.']);
        }

        jsonError('Invalid action specified.', 400);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
