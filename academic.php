<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/**
 * Normalize a track/strand code for consistent case- and space-insensitive matching.
 */
function normalizeAcademicStrandKey(string $strand): string
{
    return strtolower(preg_replace('/\s+/', '', trim($strand)) ?? '');
}

/**
 * Resolve the active teacher/adviser assigned to a specific strand + section.
 */
function resolveSectionTeacherName(PDO $pdo, string $strandCode, string $sectionName, string $preferredTeacher = ''): string
{
    $cleanStrand = trim($strandCode);
    $normStrand = normalizeAcademicStrandKey($cleanStrand);
    $cleanSection = trim($sectionName);
    $cleanPreferred = trim($preferredTeacher);

    if ($cleanSection !== '') {
        $tStmt = $pdo->prepare(
            "SELECT full_name, COALESCE(track, '') AS track FROM users
             WHERE role IN ('teacher', 'adviser')
               AND LOWER(TRIM(COALESCE(section_assignment, ''))) = LOWER(TRIM(?))
               AND status = 'active'"
        );
        $tStmt->execute([$cleanSection]);
        $candidates = $tStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($candidates as $cand) {
            $candTrack = normalizeAcademicStrandKey((string)($cand['track'] ?? ''));
            if ($normStrand !== '' && $candTrack !== '' && $candTrack === $normStrand) {
                return trim((string)$cand['full_name']);
            }
            if ($normStrand === '' && $candTrack === '') {
                return trim((string)$cand['full_name']);
            }
        }

        // Fall back to an active teacher placed on another school year of the SAME strand + section
        if ($cleanStrand !== '') {
            $siblingStmt = $pdo->prepare(
                "SELECT u.full_name, COALESCE(u.track, '') AS track
                 FROM academic_records ar
                 INNER JOIN users u
                   ON u.role IN ('teacher', 'adviser')
                  AND u.status = 'active'
                  AND (
                      LOWER(TRIM(u.full_name)) = LOWER(TRIM(ar.teacher_name))
                      OR LOWER(TRIM(u.username)) = LOWER(TRIM(ar.teacher_name))
                  )
                 WHERE LOWER(REPLACE(TRIM(ar.strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))
                   AND LOWER(TRIM(ar.section_name)) = LOWER(TRIM(?))
                   AND TRIM(COALESCE(ar.teacher_name, '')) != ''
                 ORDER BY ar.id ASC"
            );
            $siblingStmt->execute([$cleanStrand, $cleanSection]);
            foreach ($siblingStmt->fetchAll(PDO::FETCH_ASSOC) as $sib) {
                $sibTrack = normalizeAcademicStrandKey((string)($sib['track'] ?? ''));
                if ($sibTrack === '' || $sibTrack === $normStrand) {
                    return trim((string)$sib['full_name']);
                }
            }
        }
    }

    if ($cleanPreferred !== '') {
        $vStmt = $pdo->prepare(
            "SELECT full_name, COALESCE(track, '') AS track FROM users
             WHERE role IN ('teacher', 'adviser')
               AND (LOWER(TRIM(full_name)) = LOWER(TRIM(?)) OR LOWER(TRIM(username)) = LOWER(TRIM(?)))
               AND status = 'active'
             LIMIT 1"
        );
        $vStmt->execute([$cleanPreferred, $cleanPreferred]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if ($vRow) {
            $vTrack = normalizeAcademicStrandKey((string)($vRow['track'] ?? ''));
            if ($normStrand === '' || $vTrack === '' || $vTrack === $normStrand) {
                return trim((string)$vRow['full_name']);
            }
        }
    }

    return '';
}

try {
    $pdo = getConnection();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS academic_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            strand_code VARCHAR(20) NOT NULL,
            strand_name VARCHAR(100) NOT NULL,
            section_name VARCHAR(50) NOT NULL,
            school_year VARCHAR(20) NOT NULL DEFAULT '2026-2027',
            required_hours INT NOT NULL DEFAULT 80,
            status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
            teacher_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_strand_sec_sy (strand_code, section_name, school_year),
            INDEX idx_strand (strand_code),
            INDEX idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    try {
        $pdo->exec("ALTER TABLE academic_records ADD COLUMN teacher_name VARCHAR(255) NULL");
    } catch (Throwable $e) {}

    // Deduplicate any redundant records and enforce unique index
    try {
        $pdo->exec("
            DELETE a1 FROM academic_records a1
            INNER JOIN academic_records a2 
            ON LOWER(TRIM(a1.strand_code)) = LOWER(TRIM(a2.strand_code))
               AND LOWER(TRIM(a1.section_name)) = LOWER(TRIM(a2.section_name))
               AND LOWER(TRIM(a1.school_year)) = LOWER(TRIM(a2.school_year))
               AND a1.id > a2.id
        ");
        $pdo->exec("ALTER TABLE academic_records ADD UNIQUE KEY uq_strand_sec_sy (strand_code, section_name, school_year)");
    } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $action = trim($_GET['action'] ?? '');

        // 1. Return Section Students Roster (Modal & Advisory List)
        if ($action === 'section_students') {
            $secId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            $strand = trim($_GET['strand'] ?? $_GET['strand_code'] ?? '');
            $section = trim($_GET['section'] ?? $_GET['section_name'] ?? '');

            $rec = null;
            if ($secId > 0) {
                $stmt = $pdo->prepare('SELECT * FROM academic_records WHERE id = ?');
                $stmt->execute([$secId]);
                $rec = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$rec && ($section !== '' || $strand !== '')) {
                $stmt = $pdo->prepare('SELECT * FROM academic_records WHERE (? = "" OR strand_code = ?) AND (? = "" OR section_name = ?) LIMIT 1');
                $stmt->execute([$strand, $strand, $section, $section]);
                $rec = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            $reqHours = $rec ? (int)$rec['required_hours'] : 80;
            $secName = $rec ? $rec['section_name'] : $section;
            $strandCode = $rec ? $rec['strand_code'] : $strand;
            $strandFullName = $rec ? $rec['strand_name'] : $strandCode;
            $schoolYear = $rec ? $rec['school_year'] : '2026-2027';

            // Find teacher adviser strictly from DB (must be an active teacher/adviser in users for this strand+section)
            $rawTeacher = trim($rec['teacher_name'] ?? '');
            $recStrandCode = trim((string)($rec['strand_code'] ?? $strand));
            $teacherName = resolveSectionTeacherName($pdo, $recStrandCode, $secName, $rawTeacher);
            if ($rawTeacher !== '' && $teacherName === '') {
                $teacherName = '';
            }

            // Query students strictly from database (active student accounts matching this strand + section)
            $students = [];
            if ($secName !== '') {
                $spStmt = $pdo->prepare("
                    SELECT sp.*, u.username AS portal_username
                    FROM student_profiles sp
                    INNER JOIN users u ON (u.id = sp.user_id OR (u.role = 'student' AND (
                        (sp.email IS NOT NULL AND sp.email != '' AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                        OR LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name))
                        OR (sp.lrn IS NOT NULL AND sp.lrn != '' AND sp.lrn = u.username)
                    )))
                    WHERE u.role = 'student' AND u.status = 'active' AND sp.status = 'active'
                      AND LOWER(TRIM(sp.section)) = LOWER(TRIM(?))
                      AND (
                          ? = ''
                          OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(sp.strand), ''), TRIM(sp.track), '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))
                          OR LOWER(REPLACE(TRIM(COALESCE(sp.track, '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))
                      )
                    GROUP BY sp.id
                    ORDER BY sp.full_name ASC
                ");
                $spStmt->execute([$secName, $recStrandCode, $recStrandCode, $recStrandCode]);
                $spRows = $spStmt->fetchAll(PDO::FETCH_ASSOC);
                $hoursMap = getStudentRenderedHoursMap($pdo, $spRows);
                foreach ($spRows as $idx => $sp) {
                    $rend = round((float)($hoursMap[$idx] ?? 0), 2);
                    $comp = trim($sp['company_assignment'] ?? '');
                    if ($comp === '' || strtolower($comp) === 'not assigned') {
                        $comp = 'Not yet placed';
                    }
                    $sex = strtoupper(substr(trim($sp['gender'] ?? 'M'), 0, 1));
                    if ($sex !== 'F') $sex = 'M';
                    $status = $rend >= $reqHours ? 'Completed' : ($rend === 0.0 ? 'Pending' : 'Ongoing');
                    $students[] = [
                        'id' => (int)$sp['id'],
                        'lrn' => $sp['lrn'] ?: (string)(136512300000 + (int)$sp['id']),
                        'name' => $sp['full_name'],
                        'sex' => $sex,
                        'company' => $comp,
                        'rendered' => $rend,
                        'status' => $status
                    ];
                }
            }

            jsonSuccess([
                'section' => [
                    'id' => $secId,
                    'strandCode' => $strandCode,
                    'strandName' => $strandFullName,
                    'sectionName' => $secName,
                    'teacher' => $teacherName,
                    'schoolYear' => $schoolYear,
                    'hours' => $reqHours,
                    'studentCount' => count($students)
                ],
                'students' => $students
            ]);
        }

        $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
        $strand = trim($_GET['strand'] ?? '');

        if ($id) {
            $stmt = $pdo->prepare('SELECT * FROM academic_records WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                jsonError('Academic record not found.', 404);
            }
            $secKey = strtolower(trim($row['section_name']));
            $rowStrand = trim((string)($row['strand_code'] ?? ''));
            $stCount = 0;
            try {
                $cStmt = $pdo->prepare("
                    SELECT COUNT(DISTINCT sp.id)
                    FROM student_profiles sp
                    INNER JOIN users u ON (u.id = sp.user_id OR (u.role = 'student' AND (
                        (sp.email IS NOT NULL AND sp.email != '' AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                        OR LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name))
                        OR (sp.lrn IS NOT NULL AND sp.lrn != '' AND sp.lrn = u.username)
                    )))
                    WHERE u.role = 'student' AND u.status = 'active' AND sp.status = 'active'
                      AND LOWER(TRIM(sp.section)) = ?
                      AND (
                          ? = ''
                          OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(sp.strand), ''), TRIM(sp.track), '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))
                          OR LOWER(REPLACE(TRIM(COALESCE(sp.track, '')), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', ''))
                      )
                ");
                $cStmt->execute([$secKey, $rowStrand, $rowStrand, $rowStrand]);
                $stCount = (int)$cStmt->fetchColumn();
            } catch (Throwable $e) {}

            $rawTeacher = trim($row['teacher_name'] ?? '');
            $teacherName = resolveSectionTeacherName($pdo, $rowStrand, (string)($row['section_name'] ?? ''), $rawTeacher);

            jsonSuccess([
                'id' => (int)$row['id'],
                'strandCode' => $row['strand_code'],
                'strandName' => $row['strand_name'],
                'sectionName' => $row['section_name'],
                'teacherName' => $teacherName,
                'schoolYear' => $row['school_year'],
                'requiredHours' => (int)$row['required_hours'],
                'studentCount' => (int)$stCount,
                'status' => $row['status'],
                'createdAt' => $row['created_at'],
                'updatedAt' => $row['updated_at']
            ]);
        }

        $query = 'SELECT * FROM academic_records';
        $params = [];
        if ($strand !== '') {
            $query .= ' WHERE strand_code = ?';
            $params[] = $strand;
        }
        $query .= ' ORDER BY strand_code ASC, section_name ASC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Deduplicate rows defensively by strand_code + section_name + school_year
        $uniqueRowsMap = [];
        foreach ($rows as $r) {
            $uKey = strtolower(trim($r['strand_code'])) . '::' . strtolower(trim($r['section_name'])) . '::' . strtolower(trim($r['school_year']));
            if (!isset($uniqueRowsMap[$uKey])) {
                $uniqueRowsMap[$uKey] = $r;
            } else {
                if (empty(trim($uniqueRowsMap[$uKey]['teacher_name'] ?? '')) && !empty(trim($r['teacher_name'] ?? ''))) {
                    $uniqueRowsMap[$uKey]['teacher_name'] = $r['teacher_name'];
                }
            }
        }
        $rows = array_values($uniqueRowsMap);

        // Clean up any orphaned student profiles whose user account was deleted from users
        try {
            $pdo->exec("
                DELETE sp FROM student_profiles sp
                LEFT JOIN users u ON (u.id = sp.user_id OR (u.role = 'student' AND (
                    (sp.email IS NOT NULL AND sp.email != '' AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                    OR LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name))
                    OR (sp.lrn IS NOT NULL AND sp.lrn != '' AND sp.lrn = u.username)
                )))
                WHERE u.id IS NULL OR u.role != 'student' OR u.status != 'active'
            ");
        } catch (Throwable $e) {}

        // Fetch actual student counts per strand + section (active student accounts only)
        $countsMap = [];
        try {
            $cRows = $pdo->query("
                SELECT DISTINCT sp.id, LOWER(TRIM(sp.section)) as sec,
                       COALESCE(NULLIF(TRIM(sp.strand), ''), TRIM(sp.track), '') as primary_strand,
                       COALESCE(TRIM(sp.track), '') as track_val
                FROM student_profiles sp
                INNER JOIN users u ON (u.id = sp.user_id OR (u.role = 'student' AND (
                    (sp.email IS NOT NULL AND sp.email != '' AND LOWER(TRIM(sp.email)) = LOWER(TRIM(u.email)))
                    OR LOWER(TRIM(sp.full_name)) = LOWER(TRIM(u.full_name))
                    OR (sp.lrn IS NOT NULL AND sp.lrn != '' AND sp.lrn = u.username)
                )))
                WHERE u.role = 'student' AND u.status = 'active' AND sp.status = 'active'
                  AND sp.section IS NOT NULL AND TRIM(sp.section) != ''
            ")->fetchAll(PDO::FETCH_ASSOC);
            $seenIdsPerKey = [];
            foreach ($cRows as $cr) {
                $sid = (int)$cr['id'];
                $secK = strtolower(trim((string)($cr['sec'] ?? '')));
                $strK1 = normalizeAcademicStrandKey((string)($cr['primary_strand'] ?? ''));
                $strK2 = normalizeAcademicStrandKey((string)($cr['track_val'] ?? ''));
                $keys = [];
                if ($strK1 !== '') $keys[] = $strK1 . '::' . $secK;
                if ($strK2 !== '' && $strK2 !== $strK1) $keys[] = $strK2 . '::' . $secK;
                foreach ($keys as $compKey) {
                    if (!isset($seenIdsPerKey[$compKey][$sid])) {
                        $seenIdsPerKey[$compKey][$sid] = true;
                        $countsMap[$compKey] = ($countsMap[$compKey] ?? 0) + 1;
                    }
                }
            }
        } catch (Throwable $e) {}

        // Fetch valid active teachers keyed strictly by (track/strand + section)
        $teachersByStrandSec = [];
        $activeTeacherNames = [];
        $activeTeacherTracks = [];
        $sameStrandRecordsTeacherMap = [];
        try {
            $tRows = $pdo->query("SELECT TRIM(COALESCE(track, '')) as trk, TRIM(section_assignment) as sec, full_name, username FROM users WHERE role IN ('teacher', 'adviser') AND status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tRows as $tr) {
                $tTrkKey = normalizeAcademicStrandKey((string)($tr['trk'] ?? ''));
                $tSecKey = strtolower(trim((string)($tr['sec'] ?? '')));
                if ($tSecKey !== '') {
                    $teachersByStrandSec[$tTrkKey . '::' . $tSecKey] = $tr['full_name'];
                }
                if (!empty($tr['full_name'])) {
                    $fnKey = strtolower(trim($tr['full_name']));
                    $activeTeacherNames[$fnKey] = $tr['full_name'];
                    $activeTeacherTracks[$fnKey] = $tTrkKey;
                }
                if (!empty($tr['username'])) {
                    $unKey = strtolower(trim($tr['username']));
                    $activeTeacherNames[$unKey] = $tr['full_name'];
                    $activeTeacherTracks[$unKey] = $tTrkKey;
                }
            }

            // Same-strand fallback only: reuse active teacher assigned to another SY of the SAME strand + section
            $arTeacherRows = $pdo->query("SELECT TRIM(strand_code) AS sc, TRIM(section_name) AS sec, TRIM(teacher_name) AS tname FROM academic_records WHERE TRIM(COALESCE(teacher_name, '')) != '' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($arTeacherRows as $arRow) {
                $arStrandKey = normalizeAcademicStrandKey((string)($arRow['sc'] ?? ''));
                $arSecKey = strtolower(trim((string)($arRow['sec'] ?? '')));
                $arTKey = strtolower(trim((string)($arRow['tname'] ?? '')));
                $compKey = $arStrandKey . '::' . $arSecKey;
                if ($arStrandKey !== '' && $arSecKey !== '' && $arTKey !== '' && !isset($sameStrandRecordsTeacherMap[$compKey]) && isset($activeTeacherNames[$arTKey])) {
                    $candTrack = $activeTeacherTracks[$arTKey] ?? '';
                    if ($candTrack === '' || $candTrack === $arStrandKey) {
                        $sameStrandRecordsTeacherMap[$compKey] = $activeTeacherNames[$arTKey];
                    }
                }
            }
        } catch (Throwable $e) {}

        // Map real database records
        $data = array_map(function($r) use ($countsMap, $teachersByStrandSec, $sameStrandRecordsTeacherMap, $activeTeacherNames, $activeTeacherTracks, $pdo) {
            $strandKey = normalizeAcademicStrandKey((string)($r['strand_code'] ?? ''));
            $secKey = strtolower(trim((string)($r['section_name'] ?? '')));
            $compKey = $strandKey . '::' . $secKey;
            $rawTeacher = trim($r['teacher_name'] ?? '');
            $rawTKey = strtolower($rawTeacher);

            // Ensure assigned teacher belongs to this exact strand + section (or has matching track / blank track)
            $teacher = '';
            if (isset($teachersByStrandSec[$compKey])) {
                $teacher = $teachersByStrandSec[$compKey];
            } elseif ($rawTeacher !== '' && isset($activeTeacherNames[$rawTKey])) {
                $candTrack = $activeTeacherTracks[$rawTKey] ?? '';
                if ($candTrack === '' || $candTrack === $strandKey) {
                    $teacher = $activeTeacherNames[$rawTKey];
                }
            } elseif (isset($sameStrandRecordsTeacherMap[$compKey])) {
                $teacher = $sameStrandRecordsTeacherMap[$compKey];
            }

            if ($teacher !== '' && strcasecmp($rawTeacher, $teacher) !== 0) {
                try {
                    $pdo->prepare('UPDATE academic_records SET teacher_name = ? WHERE id = ?')->execute([$teacher, (int)$r['id']]);
                } catch (Throwable $e) {}
            } elseif ($teacher === '' && $rawTeacher !== '') {
                // Clean up stale, deleted, or cross-strand mismatched teacher from database
                try {
                    $pdo->prepare('UPDATE academic_records SET teacher_name = NULL WHERE id = ?')->execute([(int)$r['id']]);
                } catch (Throwable $e) {}
            }

            $stCount = $countsMap[$compKey] ?? 0;

            return [
                'id' => (int)$r['id'],
                'strandCode' => $r['strand_code'],
                'strandName' => $r['strand_name'],
                'sectionName' => $r['section_name'],
                'teacherName' => $teacher,
                'schoolYear' => $r['school_year'],
                'requiredHours' => (int)$r['required_hours'],
                'studentCount' => (int)$stCount,
                'status' => $r['status'],
                'createdAt' => $r['created_at'],
                'updatedAt' => $r['updated_at']
            ];
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $strandCode = trim($input['strandCode'] ?? $input['strand_code'] ?? '');
        $strandName = formatFormalTitleCase($input['strandName'] ?? $input['strand_name'] ?? '');
        $sectionName = formatFormalTitleCase($input['sectionName'] ?? $input['section_name'] ?? '');
        $teacherName = formatFormalTitleCase($input['teacherName'] ?? $input['teacher_name'] ?? '');
        $schoolYear = trim($input['schoolYear'] ?? $input['school_year'] ?? '2026-2027');
        $requiredHours = (int)($input['requiredHours'] ?? $input['required_hours'] ?? 80);
        $status = trim($input['status'] ?? 'active');

        // Assign active teacher scoped to this strand + section
        $teacherName = resolveSectionTeacherName($pdo, $strandCode, $sectionName, $teacherName);

        if ($strandCode === '' || $strandName === '' || $sectionName === '') {
            jsonError('Strand Code, Strand Name, and Section Name are required.');
        }

        // Duplicate check: ensure section under strand and school year is unique
        $dupStmt = $pdo->prepare('
            SELECT id, strand_code, section_name, school_year 
            FROM academic_records 
            WHERE LOWER(TRIM(strand_code)) = LOWER(TRIM(?))
              AND LOWER(TRIM(section_name)) = LOWER(TRIM(?))
              AND LOWER(TRIM(school_year)) = LOWER(TRIM(?))
            LIMIT 1
        ');
        $dupStmt->execute([$strandCode, $sectionName, $schoolYear]);
        if ($dupStmt->fetch()) {
            jsonError("Section '{$sectionName}' already exists under strand '{$strandCode}' for school year {$schoolYear}.", 409);
        }

        $stmt = $pdo->prepare('
            INSERT INTO academic_records (strand_code, strand_name, section_name, teacher_name, school_year, required_hours, status)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([$strandCode, $strandName, $sectionName, $teacherName ?: null, $schoolYear, $requiredHours, $status]);
        $newId = (int)$pdo->lastInsertId();

        if ($teacherName !== '' && $strandCode !== '' && $sectionName !== '') {
            try {
                $pdo->prepare("UPDATE academic_records SET teacher_name = ? WHERE LOWER(REPLACE(TRIM(strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')) AND LOWER(TRIM(section_name)) = LOWER(TRIM(?)) AND TRIM(COALESCE(teacher_name, '')) = ''")
                    ->execute([$teacherName, $strandCode, $sectionName]);
            } catch (Throwable $e) {}
        }

        logAudit(
            $pdo,
            $actor['username'],
            $actor['userId'],
            'Created academic record',
            'academic_record',
            $newId,
            'success',
            "Strand: {$strandCode} | Section: {$sectionName} | SY: {$schoolYear}"
        );

        jsonSuccess([
            'id' => $newId,
            'strandCode' => $strandCode,
            'strandName' => $strandName,
            'sectionName' => $sectionName,
            'teacherName' => $teacherName,
            'schoolYear' => $schoolYear,
            'requiredHours' => $requiredHours,
            'studentCount' => 0,
            'status' => $status,
            'createdAt' => date('Y-m-d H:i:s'),
            'updatedAt' => date('Y-m-d H:i:s')
        ]);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);

        if (!$id) {
            jsonError('Academic record ID is required for update.');
        }

        $stmt = $pdo->prepare('SELECT * FROM academic_records WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            jsonError('Academic record not found.', 404);
        }

        $strandCode = trim($input['strandCode'] ?? $input['strand_code'] ?? $existing['strand_code']);
        $strandName = formatFormalTitleCase($input['strandName'] ?? $input['strand_name'] ?? $existing['strand_name']);
        $sectionName = formatFormalTitleCase($input['sectionName'] ?? $input['section_name'] ?? $existing['section_name']);
        $teacherName = formatFormalTitleCase($input['teacherName'] ?? $input['teacher_name'] ?? $existing['teacher_name'] ?? '');
        $schoolYear = trim($input['schoolYear'] ?? $input['school_year'] ?? $existing['school_year']);
        $requiredHours = (int)($input['requiredHours'] ?? $input['required_hours'] ?? $existing['required_hours']);
        $status = trim($input['status'] ?? $existing['status']);

        // Assign active teacher scoped to this strand + section
        $teacherName = resolveSectionTeacherName($pdo, $strandCode, $sectionName, $teacherName);

        // Duplicate check on update if section name, strand, or school year conflicts with another record
        $dupCheckStmt = $pdo->prepare('
            SELECT id FROM academic_records
            WHERE LOWER(TRIM(strand_code)) = LOWER(TRIM(?))
              AND LOWER(TRIM(section_name)) = LOWER(TRIM(?))
              AND LOWER(TRIM(school_year)) = LOWER(TRIM(?))
              AND id != ?
            LIMIT 1
        ');
        $dupCheckStmt->execute([$strandCode, $sectionName, $schoolYear, $id]);
        if ($dupCheckStmt->fetch()) {
            jsonError("Section '{$sectionName}' already exists under strand '{$strandCode}' for school year {$schoolYear}.", 409);
        }

        $updateStmt = $pdo->prepare('
            UPDATE academic_records
            SET strand_code = ?, strand_name = ?, section_name = ?, teacher_name = ?, school_year = ?, required_hours = ?, status = ?
            WHERE id = ?
        ');
        $updateStmt->execute([$strandCode, $strandName, $sectionName, $teacherName ?: null, $schoolYear, $requiredHours, $status, $id]);

        if ($teacherName !== '' && $strandCode !== '' && $sectionName !== '') {
            try {
                $pdo->prepare("UPDATE academic_records SET teacher_name = ? WHERE LOWER(REPLACE(TRIM(strand_code), ' ', '')) = LOWER(REPLACE(TRIM(?), ' ', '')) AND LOWER(TRIM(section_name)) = LOWER(TRIM(?)) AND TRIM(COALESCE(teacher_name, '')) = ''")
                    ->execute([$teacherName, $strandCode, $sectionName]);
            } catch (Throwable $e) {}
        }

        logAudit(
            $pdo,
            $actor['username'],
            $actor['userId'],
            'Updated academic record',
            'academic_record',
            $id,
            'success',
            "Strand: {$strandCode} | Section: {$sectionName}"
        );

        jsonSuccess([
            'id' => $id,
            'strandCode' => $strandCode,
            'strandName' => $strandName,
            'sectionName' => $sectionName,
            'teacherName' => $teacherName,
            'schoolYear' => $schoolYear,
            'requiredHours' => $requiredHours,
            'status' => $status,
            'createdAt' => $existing['created_at'],
            'updatedAt' => date('Y-m-d H:i:s')
        ]);
    }

    if ($method === 'DELETE') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);

        if (!$id && (!empty($input['strandCode']) || !empty($input['strand_code']) || !empty($_GET['strandCode']) || !empty($_GET['strand_code']))) {
            $sc = trim($input['strandCode'] ?? $input['strand_code'] ?? $_GET['strandCode'] ?? $_GET['strand_code'] ?? '');
            $sn = trim($input['sectionName'] ?? $input['section_name'] ?? $_GET['sectionName'] ?? $_GET['section_name'] ?? '');
            $findSql = 'SELECT id, strand_code, section_name FROM academic_records WHERE strand_code = ?' . ($sn !== '' ? ' AND section_name = ?' : '') . ' LIMIT 1';
            $findStmt = $pdo->prepare($findSql);
            if ($sn !== '') {
                $findStmt->execute([$sc, $sn]);
            } else {
                $findStmt->execute([$sc]);
            }
            $foundRec = $findStmt->fetch(PDO::FETCH_ASSOC);
            if ($foundRec) {
                $id = (int)$foundRec['id'];
            }
        }

        if (!$id) {
            jsonError('Academic record ID is required for deletion.');
        }

        $stmt = $pdo->prepare('SELECT strand_code, section_name FROM academic_records WHERE id = ?');
        $stmt->execute([$id]);
        $rec = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rec) {
            jsonError('Academic record not found.', 404);
        }

        $sc = trim($rec['strand_code'] ?? '');
        $sn = trim($rec['section_name'] ?? '');

        // Check if there are real students in database
        $checkStmt = $pdo->prepare('
            SELECT COUNT(*) FROM student_profiles 
            WHERE (LOWER(TRIM(track)) = LOWER(?) OR LOWER(TRIM(strand)) = LOWER(?) OR LOWER(TRIM(track)) LIKE ? OR LOWER(TRIM(strand)) LIKE ?)
              AND (LOWER(TRIM(section)) = LOWER(?) OR LOWER(TRIM(section)) LIKE ? OR ? = "")
        ');
        $checkStmt->execute([$sc, $sc, "%{$sc}%", "%{$sc}%", $sn, "%{$sn}%", $sn]);
        $assignedCount = (int)$checkStmt->fetchColumn();

        if ($assignedCount > 0) {
            jsonError("Cannot delete '{$sc} - {$sn}': There are {$assignedCount} student intern(s) currently enrolled or assigned to this strand/section.", 400);
        }

        $delStmt = $pdo->prepare('DELETE FROM academic_records WHERE id = ?');
        $delStmt->execute([$id]);

        logAudit(
            $pdo,
            $actor['username'],
            $actor['userId'],
            'Deleted academic record',
            'academic_record',
            $id,
            'success',
            "Strand: " . ($rec['strand_code'] ?? 'ID ' . $id) . " | Section: " . ($rec['section_name'] ?? '')
        );

        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
