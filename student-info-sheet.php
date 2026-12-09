<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders('GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = getConnection();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `student_information_sheets` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `student_id` int(11) NOT NULL,
          `name` varchar(255) DEFAULT NULL,
          `date_of_birth` varchar(50) DEFAULT NULL,
          `place_of_birth` varchar(255) DEFAULT NULL,
          `father_name` varchar(255) DEFAULT NULL,
          `mother_name` varchar(255) DEFAULT NULL,
          `guardian_name` varchar(255) DEFAULT NULL,
          `permanent_address` text DEFAULT NULL,
          `email_address` varchar(255) DEFAULT NULL,
          `cellphone_number` varchar(50) DEFAULT NULL,
          `religion` varchar(100) DEFAULT NULL,
          `allergies` varchar(255) DEFAULT NULL,
          `hobbies` varchar(255) DEFAULT NULL,
          `extracurricular_activities` text DEFAULT NULL,
          `self_description_word` varchar(255) DEFAULT NULL,
          `memorable_subject` text DEFAULT NULL,
          `career_path` text DEFAULT NULL,
          `life_philosophy` text DEFAULT NULL,
          `abroad_plans` text DEFAULT NULL,
          `dreams_ambitions` text DEFAULT NULL,
          `ambition_plan` text DEFAULT NULL,
          `immersion_expectations` text DEFAULT NULL,
          `submitted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uk_student` (`student_id`),
          CONSTRAINT `fk_info_sheet_student` FOREIGN KEY (`student_id`)
            REFERENCES `student_profiles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    foreach ([
        "ALTER TABLE student_information_sheets ADD COLUMN age INT NULL AFTER date_of_birth",
        "ALTER TABLE student_information_sheets ADD COLUMN sex VARCHAR(20) NULL AFTER place_of_birth",
        "ALTER TABLE student_information_sheets ADD COLUMN civil_status VARCHAR(50) NULL AFTER sex"
    ] as $colSql) {
        try { $pdo->exec($colSql); } catch (Throwable $e) {}
    }

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();
    $input = getJsonInput();
    $actor = actorFromRequest($input);

    $rawEffRole = strtolower(trim((string)($sessionUser['role'] ?? $actor['role'] ?? '')));
    $rawEffUser = trim((string)($sessionUser['username'] ?? $actor['username'] ?? ''));
    $effectiveRole = ($rawEffRole === 'guest') ? '' : $rawEffRole;
    $effectiveUsername = (strtolower($rawEffUser) === 'guest') ? '' : $rawEffUser;
    $effectiveUserId = (int)($sessionUser['id'] ?? $actor['userId'] ?? ($input['userId'] ?? ($input['user_id'] ?? ($_GET['userId'] ?? ($_GET['user_id'] ?? 0)))));
    $effectiveEmail = trim((string)($sessionUser['email'] ?? ($input['actorEmail'] ?? ($input['email_address'] ?? ($input['email'] ?? ($_GET['email'] ?? ''))))));
    $effectiveFullName = trim((string)($sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? '')));

    if (($effectiveUserId <= 0 || $effectiveRole === '' || $effectiveEmail === '') && $effectiveUsername !== '') {
        try {
            $uLookup = $pdo->prepare('SELECT id, username, role, email, full_name FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
            $uLookup->execute([$effectiveUsername]);
            $uFound = $uLookup->fetch(PDO::FETCH_ASSOC);
            if ($uFound) {
                if ($effectiveUserId <= 0) $effectiveUserId = (int)$uFound['id'];
                if ($effectiveRole === '') $effectiveRole = strtolower(trim((string)$uFound['role']));
                if ($effectiveEmail === '') $effectiveEmail = trim((string)($uFound['email'] ?? ''));
                if ($effectiveFullName === '') $effectiveFullName = trim((string)($uFound['full_name'] ?? ''));
            }
        } catch (Throwable $e) {}
    }

    $normalizeNameTokens = function(string $raw): array {
        $clean = strtolower(trim(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $raw)));
        $parts = array_values(array_filter(explode(' ', $clean), function($p) {
            return strlen($p) > 1;
        }));
        sort($parts);
        return $parts;
    };

    $resolveProfileId = function() use ($pdo, $sessionUser, $effectiveRole, $effectiveUsername, $effectiveUserId, $effectiveEmail, $effectiveFullName, $input, $method, $normalizeNameTokens): ?int {
        $rawStudent = trim((string)($_GET['studentId'] ?? ($_GET['student_id'] ?? ($_GET['studentUsername'] ?? ($input['studentId'] ?? ($input['student_id'] ?? ($input['studentUsername'] ?? '')))))));
        if ($rawStudent === '' && $method === 'GET') {
            $rawStudent = trim((string)($_GET['username'] ?? ($_GET['name'] ?? ($_GET['studentName'] ?? ($_GET['student_name'] ?? '')))));
        }
        $hintName = trim((string)($_GET['studentName'] ?? ($_GET['student_name'] ?? ($_GET['name'] ?? ($input['studentName'] ?? ($input['name'] ?? ''))))));
        $hintLrn = trim((string)($_GET['lrn'] ?? ($input['lrn'] ?? '')));
        $hintUsername = trim((string)($_GET['username'] ?? ($_GET['studentUsername'] ?? ($input['username'] ?? $effectiveUsername))));
        if (strtolower($hintUsername) === 'guest') $hintUsername = '';
        $hintEmail = trim((string)($_GET['email'] ?? ($input['email_address'] ?? ($input['email'] ?? $effectiveEmail))));

        $lookupByTokenName = function(string $targetName) use ($pdo, $normalizeNameTokens): ?int {
            $targetTokens = $normalizeNameTokens($targetName);
            if (count($targetTokens) < 2) return null;
            $rows = $pdo->query('SELECT id, full_name FROM student_profiles WHERE full_name IS NOT NULL AND full_name != ""')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $rTokens = $normalizeNameTokens((string)$r['full_name']);
                if (!empty($rTokens) && $rTokens === $targetTokens) {
                    return (int)$r['id'];
                }
            }
            return null;
        };

        if ($rawStudent !== '' && strtolower($rawStudent) !== 'guest') {
            $cleanNumeric = preg_replace('/^(st|s)-/i', '', $rawStudent);
            if (ctype_digit($cleanNumeric) && (int)$cleanNumeric > 0) {
                $numVal = (int)$cleanNumeric;
                $chk = $pdo->prepare('SELECT id FROM student_profiles WHERE id = ? OR user_id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 1');
                $chk->execute([$numVal, $numVal, $numVal]);
                $found = $chk->fetch(PDO::FETCH_ASSOC);
                if ($found) return (int)$found['id'];
            }

            // Look up by username, email, full_name, or lrn
            $chkStr = $pdo->prepare('
                SELECT sp.id FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                WHERE LOWER(TRIM(u.username)) = LOWER(TRIM(?))
                   OR LOWER(TRIM(sp.email)) = LOWER(TRIM(?))
                   OR LOWER(TRIM(sp.full_name)) = LOWER(TRIM(?))
                   OR (sp.lrn != "" AND TRIM(sp.lrn) = TRIM(?))
                ORDER BY sp.id DESC
                LIMIT 1
            ');
            $chkStr->execute([$rawStudent, $rawStudent, $rawStudent, $rawStudent]);
            $foundStr = $chkStr->fetch(PDO::FETCH_ASSOC);
            if ($foundStr) return (int)$foundStr['id'];
        }

        if ($hintLrn !== '') {
            $chkLrn = $pdo->prepare('SELECT id FROM student_profiles WHERE lrn != "" AND TRIM(lrn) = TRIM(?) ORDER BY id DESC LIMIT 1');
            $chkLrn->execute([$hintLrn]);
            $fLrn = $chkLrn->fetchColumn();
            if ($fLrn) return (int)$fLrn;
        }
        if ($effectiveUserId > 0 && ($method === 'POST' || $effectiveRole === 'student')) {
            $chkUid = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
            $chkUid->execute([$effectiveUserId]);
            $fUid = $chkUid->fetchColumn();
            if ($fUid) return (int)$fUid;
        }
        if ($hintUsername !== '') {
            $chkUser = $pdo->prepare('SELECT sp.id FROM student_profiles sp LEFT JOIN users u ON u.id = sp.user_id WHERE LOWER(TRIM(u.username)) = LOWER(TRIM(?)) ORDER BY sp.id DESC LIMIT 1');
            $chkUser->execute([$hintUsername]);
            $fUser = $chkUser->fetchColumn();
            if ($fUser) return (int)$fUser;
        }
        if ($hintEmail !== '') {
            $chkEmail = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
            $chkEmail->execute([$hintEmail]);
            $fEmail = $chkEmail->fetch(PDO::FETCH_ASSOC);
            if ($fEmail) {
                if ($effectiveUserId > 0 && $effectiveRole === 'student' && empty($fEmail['user_id'])) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$effectiveUserId, $fEmail['id']]);
                }
                return (int)$fEmail['id'];
            }
        }
        if ($hintName !== '') {
            $chkName = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
            $chkName->execute([$hintName]);
            $fName = $chkName->fetch(PDO::FETCH_ASSOC);
            if ($fName) {
                if ($effectiveUserId > 0 && $effectiveRole === 'student' && empty($fName['user_id'])) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$effectiveUserId, $fName['id']]);
                }
                return (int)$fName['id'];
            }
            $tokenId = $lookupByTokenName($hintName);
            if ($tokenId) return $tokenId;
        }

        // Never fall back to the logged-in supervisor/teacher's own ID when inspecting another student
        if ($method === 'GET' && ($effectiveRole !== 'student' || $rawStudent !== '')) {
            return null;
        }

        $spRow = null;
        if ($effectiveUserId > 0) {
            $st = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$effectiveUserId]);
            $spRow = $st->fetch(PDO::FETCH_ASSOC);
        }

        if (!$spRow && $effectiveEmail !== '') {
            $st = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
            $st->execute([$effectiveEmail]);
            $spRow = $st->fetch(PDO::FETCH_ASSOC);
            if ($spRow && $effectiveUserId > 0 && empty($spRow['user_id'])) {
                $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$effectiveUserId, $spRow['id']]);
            }
        }

        if (!$spRow && $effectiveUsername !== '') {
            $st = $pdo->prepare('
                SELECT sp.id, sp.user_id FROM student_profiles sp
                LEFT JOIN users u ON u.email = sp.email
                WHERE LOWER(TRIM(u.username)) = LOWER(TRIM(?)) OR LOWER(TRIM(sp.email)) LIKE LOWER(TRIM(?))
                ORDER BY sp.id DESC
                LIMIT 1
            ');
            $st->execute([$effectiveUsername, "{$effectiveUsername}%"]);
            $spRow = $st->fetch(PDO::FETCH_ASSOC);
            if ($spRow && $effectiveUserId > 0 && empty($spRow['user_id'])) {
                $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$effectiveUserId, $spRow['id']]);
            }
        }

        $sessionFullName = $effectiveFullName !== '' ? $effectiveFullName : $hintName;
        if (!$spRow && $sessionFullName !== '') {
            $st = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
            $st->execute([$sessionFullName]);
            $spRow = $st->fetch(PDO::FETCH_ASSOC);
            if ($spRow && $effectiveUserId > 0 && empty($spRow['user_id'])) {
                $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$effectiveUserId, $spRow['id']]);
            }
        }

        if (!$spRow && $effectiveRole === 'student' && ($effectiveUserId > 0 || $effectiveUsername !== '')) {
            $liveStudentCheck = lookupUserByUsernameOrId($pdo, $effectiveUsername, (int)$effectiveUserId);
            if (
                !$liveStudentCheck
                || strtolower(trim((string)($liveStudentCheck['role'] ?? ''))) !== 'student'
                || strtolower(trim((string)($liveStudentCheck['status'] ?? 'active'))) !== 'active'
            ) {
                jsonError('Your student account is no longer active or has been deleted.', 403, [
                    'code' => 'ACCOUNT_DELETED',
                    'forceLogout' => true,
                    'accountStatus' => $liveStudentCheck ? ($liveStudentCheck['status'] ?? 'inactive') : 'deleted'
                ]);
            }
            $effectiveUserId = (int)$liveStudentCheck['id'];
            $effectiveUsername = $liveStudentCheck['username'];
            $fullName = $sessionFullName !== '' ? $sessionFullName : $effectiveUsername;
            $email = $effectiveEmail !== '' ? $effectiveEmail : "{$effectiveUsername}@tshs.edu.ph";
            $lrn = $sessionUser['lrn'] ?? ($hintLrn !== '' ? $hintLrn : ('123' . str_pad((string)$effectiveUserId, 9, '0', STR_PAD_LEFT)));
            
            $track = $sessionUser['track'] ?? null;
            $section = $sessionUser['section'] ?? null;
            $schoolYear = $sessionUser['schoolYear'] ?? ($sessionUser['school_year'] ?? '2026-2027');
            $company = $sessionUser['companyAssignment'] ?? ($sessionUser['company'] ?? null);
            
            $ins = $pdo->prepare('
                INSERT INTO student_profiles (user_id, full_name, lrn, track, section, school_year, company_assignment, email, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, "active")
            ');
            $ins->execute([$effectiveUserId ?: null, $fullName, $lrn, $track, $section, $schoolYear, $company, $email]);
            return (int)$pdo->lastInsertId();
        }

        return $spRow ? (int)$spRow['id'] : null;
    };

    if ($method === 'GET') {
        $studentProfileId = $resolveProfileId();
        $hintName = trim((string)($_GET['studentName'] ?? ($_GET['student_name'] ?? ($_GET['name'] ?? ''))));
        $hintEmail = trim((string)($_GET['email'] ?? ''));

        $nonEmptyExpr = "(COALESCE(sis.date_of_birth,'') != '' OR COALESCE(sis.email_address,'') != '' OR COALESCE(sis.cellphone_number,'') != '' OR COALESCE(sis.career_path,'') != '' OR COALESCE(sis.immersion_expectations,'') != '' OR COALESCE(sis.permanent_address,'') != '')";

        $cleanField = static function ($val): string {
            $s = trim((string)($val ?? ''));
            if ($s === '') return '';
            if (in_array(strtolower($s), ['not provided', 'not set', 'n/a', 'na', 'none', 'null', '-', '—', 'unassigned', 'not assigned'], true)) {
                return '';
            }
            return $s;
        };

        $normalizeSex = static function ($val) use ($cleanField): string {
            $s = strtolower($cleanField($val));
            if ($s === 'm' || $s === 'male') return 'Male';
            if ($s === 'f' || $s === 'female') return 'Female';
            return '';
        };

        $normalizeCivilStatus = static function ($val) use ($cleanField): string {
            $s = strtolower($cleanField($val));
            return match ($s) {
                'single' => 'Single',
                'married' => 'Married',
                'widowed' => 'Widowed',
                'separated' => 'Separated',
                default => '',
            };
        };

        $computeAgeFromDob = static function (string $dobStr): ?int {
            if ($dobStr === '') return null;
            try {
                $ts = strtotime($dobStr);
                if ($ts === false) return null;
                $birth = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Manila'));
                $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
                $age = (int)$birth->diff($now)->y;
                return ($age >= 10 && $age <= 99) ? $age : null;
            } catch (Throwable $e) {
                return null;
            }
        };

        $pickBestFullName = static function (array $candidates) use ($cleanField): string {
            $best = '';
            $bestScore = -1;
            foreach ($candidates as $cand) {
                $v = $cleanField($cand);
                if ($v === '' || str_contains($v, '@')) continue;
                $tokens = array_values(array_filter(preg_split('/\s+/', $v) ?: [], static fn($t) => $t !== ''));
                $score = (count($tokens) * 100) + strlen($v);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $v;
                }
            }
            return $best;
        };

        $joinNameParts = static function ($first, $middle, $last, $suffix) use ($cleanField): string {
            $f = $cleanField($first);
            $m = $cleanField($middle);
            $l = $cleanField($last);
            $s = $cleanField($suffix);
            if (strtolower($s) === 'none') $s = '';
            return trim(implode(' ', array_filter([$f, $m, $l, $s], static fn($p) => $p !== '')));
        };

        try {
            ensureStudentProfileNameColumns($pdo);
        } catch (Throwable $e) {}

        $sheet = null;
        $spMeta = [];
        $rosterMeta = [];
        if ($studentProfileId) {
            $spMetaStmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.first_name, sp.middle_name, sp.last_name, sp.suffix,
                       sp.lrn, sp.email, sp.contact_number,
                       sp.dob, sp.age, sp.gender, sp.civil_status, sp.place_of_birth, sp.address, sp.guardian,
                       u.full_name AS user_full_name, u.first_name AS user_first_name, u.middle_name AS user_middle_name,
                       u.last_name AS user_last_name, u.suffix AS user_suffix,
                       u.email AS user_email, u.contact_number AS user_contact
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                WHERE sp.id = ? LIMIT 1
            ');
            $spMetaStmt->execute([$studentProfileId]);
            $spMeta = $spMetaStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            // Also check imported roster rows for any additional fields (e.g. gender/contact/name)
            try {
                $lrnLook = trim((string)($spMeta['lrn'] ?? ''));
                $emailLook = trim((string)($spMeta['email'] ?? ($spMeta['user_email'] ?? $hintEmail)));
                $nameLook = trim((string)($spMeta['full_name'] ?? $hintName));
                if ($lrnLook !== '' || $emailLook !== '' || $nameLook !== '') {
                    $rStmt = $pdo->prepare("
                        SELECT * FROM student_roster_imports
                        WHERE (? != '' AND TRIM(COALESCE(lrn, '')) = TRIM(?))
                           OR (? != '' AND LOWER(TRIM(COALESCE(email, ''))) = LOWER(TRIM(?)))
                           OR (? != '' AND LOWER(TRIM(COALESCE(full_name, ''))) = LOWER(TRIM(?)))
                        ORDER BY id DESC
                        LIMIT 1
                    ");
                    $rStmt->execute([$lrnLook, $lrnLook, $emailLook, $emailLook, $nameLook, $nameLook]);
                    $rosterMeta = $rStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                }
            } catch (Throwable $e) {}

            $matchName = trim((string)($spMeta['full_name'] ?? $hintName));
            $matchUserId = (int)($spMeta['user_id'] ?? 0);
            $matchLrn = trim((string)($spMeta['lrn'] ?? ''));
            $matchEmail = trim((string)($spMeta['email'] ?: ($spMeta['user_email'] ?? $hintEmail)));
            $matchPhone = trim((string)($spMeta['contact_number'] ?: ($spMeta['user_contact'] ?? '')));
            if (strlen(preg_replace('/\D/', '', $matchPhone)) < 7) {
                $matchPhone = '';
            }

            $lookupStmt = $pdo->prepare("
                SELECT sis.* FROM student_information_sheets sis
                LEFT JOIN student_profiles sp ON sp.id = sis.student_id
                WHERE sis.student_id = ?
                   OR (? > 0 AND sp.user_id = ?)
                   OR (? != '' AND TRIM(sp.lrn) = TRIM(?))
                   OR (? != '' AND LOWER(TRIM(sp.full_name)) = LOWER(TRIM(?)))
                   OR (? != '' AND LOWER(TRIM(sis.name)) = LOWER(TRIM(?)))
                   OR (? != '' AND LOWER(TRIM(sis.email_address)) = LOWER(TRIM(?)))
                   OR (? != '' AND TRIM(sis.cellphone_number) = TRIM(?))
                ORDER BY {$nonEmptyExpr} DESC, (sis.student_id = ?) DESC, sis.id DESC
                LIMIT 1
            ");
            $lookupStmt->execute([
                $studentProfileId,
                $matchUserId, $matchUserId,
                $matchLrn, $matchLrn,
                $matchName, $matchName,
                $matchName, $matchName,
                $matchEmail, $matchEmail,
                $matchPhone, $matchPhone,
                $studentProfileId
            ]);
            $sheet = $lookupStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            if (!$sheet && $matchName !== '') {
                $targetTokens = $normalizeNameTokens($matchName);
                if (count($targetTokens) >= 2) {
                    $allSheets = $pdo->query("SELECT * FROM student_information_sheets WHERE name IS NOT NULL AND name != '' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($allSheets as $cand) {
                        if ($normalizeNameTokens((string)$cand['name']) === $targetTokens) {
                            $sheet = $cand;
                            break;
                        }
                    }
                }
            }
        } elseif ($hintName !== '' || $hintEmail !== '') {
            $nameOnlyStmt = $pdo->prepare("
                SELECT * FROM student_information_sheets sis
                WHERE (? != '' AND LOWER(TRIM(sis.name)) = LOWER(TRIM(?)))
                   OR (? != '' AND LOWER(TRIM(sis.email_address)) = LOWER(TRIM(?)))
                ORDER BY {$nonEmptyExpr} DESC, sis.id DESC
                LIMIT 1
            ");
            $nameOnlyStmt->execute([$hintName, $hintName, $hintEmail, $hintEmail]);
            $sheet = $nameOnlyStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$sheet && $hintName !== '') {
                $targetTokens = $normalizeNameTokens($hintName);
                if (count($targetTokens) >= 2) {
                    $allSheets = $pdo->query("SELECT * FROM student_information_sheets WHERE name IS NOT NULL AND name != '' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($allSheets as $cand) {
                        if ($normalizeNameTokens((string)$cand['name']) === $targetTokens) {
                            $sheet = $cand;
                            break;
                        }
                    }
                }
            }
            if ($sheet && !empty($sheet['student_id'])) {
                $studentProfileId = (int)$sheet['student_id'];
            }
        }

        // Fallback user record lookup when student_profiles row was not hydrated
        $userMeta = [];
        if (empty($spMeta) && ($effectiveUserId > 0 || $effectiveUsername !== '')) {
            try {
                if ($effectiveUserId > 0) {
                    $uMetaStmt = $pdo->prepare('SELECT full_name, first_name, middle_name, last_name, suffix, email, contact_number FROM users WHERE id = ? LIMIT 1');
                    $uMetaStmt->execute([$effectiveUserId]);
                } else {
                    $uMetaStmt = $pdo->prepare('SELECT full_name, first_name, middle_name, last_name, suffix, email, contact_number FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
                    $uMetaStmt->execute([$effectiveUsername]);
                }
                $userMeta = $uMetaStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {}
        }

        $prefillName = $pickBestFullName([
            $joinNameParts($spMeta['first_name'] ?? '', $spMeta['middle_name'] ?? '', $spMeta['last_name'] ?? '', $spMeta['suffix'] ?? ''),
            $spMeta['full_name'] ?? '',
            $joinNameParts($spMeta['user_first_name'] ?? '', $spMeta['user_middle_name'] ?? '', $spMeta['user_last_name'] ?? '', $spMeta['user_suffix'] ?? ''),
            $spMeta['user_full_name'] ?? '',
            $joinNameParts($userMeta['first_name'] ?? '', $userMeta['middle_name'] ?? '', $userMeta['last_name'] ?? '', $userMeta['suffix'] ?? ''),
            $userMeta['full_name'] ?? '',
            $joinNameParts($rosterMeta['first_name'] ?? '', $rosterMeta['middle_name'] ?? '', $rosterMeta['last_name'] ?? '', $rosterMeta['suffix'] ?? ''),
            $rosterMeta['full_name'] ?? '',
            $effectiveFullName,
            $hintName,
        ]);

        $prefillDob = $cleanField($spMeta['dob'] ?? ($rosterMeta['dob'] ?? ''));
        $prefillAgeRaw = !empty($spMeta['age']) ? (int)$spMeta['age'] : null;
        $prefillAge = ($prefillAgeRaw && $prefillAgeRaw >= 10 && $prefillAgeRaw <= 99)
            ? $prefillAgeRaw
            : $computeAgeFromDob($prefillDob);
        $prefillSex = $normalizeSex($spMeta['gender'] ?? ($rosterMeta['gender'] ?? ($rosterMeta['sex'] ?? '')));
        $prefillCivil = $normalizeCivilStatus($spMeta['civil_status'] ?? ($rosterMeta['civil_status'] ?? ''));
        $prefillPob = $cleanField($spMeta['place_of_birth'] ?? ($rosterMeta['place_of_birth'] ?? ''));
        $prefillGuardian = $cleanField($spMeta['guardian'] ?? ($rosterMeta['guardian'] ?? ''));
        $prefillAddress = $cleanField($spMeta['address'] ?? ($rosterMeta['address'] ?? ''));
        $prefillEmail = $cleanField($spMeta['email'] ?? '') ?: ($cleanField($spMeta['user_email'] ?? '') ?: ($cleanField($userMeta['email'] ?? '') ?: ($cleanField($rosterMeta['email'] ?? '') ?: $cleanField($hintEmail))));
        $prefillPhone = $cleanField($spMeta['contact_number'] ?? '') ?: ($cleanField($spMeta['user_contact'] ?? '') ?: ($cleanField($userMeta['contact_number'] ?? '') ?: $cleanField($rosterMeta['contact_number'] ?? '')));
        if (str_contains($prefillPhone, '@')) {
            $prefillPhone = '';
        }

        // Prefer authoritative `users` account name (always updated on Profile save), then `student_profiles`
        $userHasSplitName = ($cleanField($spMeta['user_first_name'] ?? '') !== '' && $cleanField($spMeta['user_last_name'] ?? '') !== '')
            || ($cleanField($userMeta['first_name'] ?? '') !== '' && $cleanField($userMeta['last_name'] ?? '') !== '');
        $authoritativeFullName = $cleanField($spMeta['user_full_name'] ?? '')
            ?: ($cleanField($userMeta['full_name'] ?? '')
            ?: ($cleanField($spMeta['full_name'] ?? '')
            ?: ($cleanField($rosterMeta['full_name'] ?? '') ?: ($effectiveFullName ?: $hintName))));

        $regSource = [
            'first_name'  => $cleanField($spMeta['user_first_name'] ?? '') ?: ($cleanField($userMeta['first_name'] ?? '') ?: ($cleanField($spMeta['first_name'] ?? '') ?: $cleanField($rosterMeta['first_name'] ?? ''))),
            'middle_name' => $userHasSplitName
                ? ($cleanField($spMeta['user_middle_name'] ?? '') ?: $cleanField($userMeta['middle_name'] ?? ''))
                : ($cleanField($spMeta['middle_name'] ?? '') ?: $cleanField($rosterMeta['middle_name'] ?? '')),
            'last_name'   => $cleanField($spMeta['user_last_name'] ?? '') ?: ($cleanField($userMeta['last_name'] ?? '') ?: ($cleanField($spMeta['last_name'] ?? '') ?: $cleanField($rosterMeta['last_name'] ?? ''))),
            'suffix'      => $userHasSplitName
                ? ($cleanField($spMeta['user_suffix'] ?? '') ?: $cleanField($userMeta['suffix'] ?? ''))
                : ($cleanField($spMeta['suffix'] ?? '') ?: $cleanField($rosterMeta['suffix'] ?? '')),
            'full_name'   => $authoritativeFullName,
        ];
        $regParts = resolvePersonNameParts([], $regSource);
        $regFirst = $cleanField($regParts['firstName'] ?? '');
        $regMiddle = $cleanField($regParts['middleName'] ?? '');
        $regLast = $cleanField($regParts['lastName'] ?? '');
        $regSuffix = $cleanField($regParts['suffix'] ?? '');
        $regFull = $cleanField($regParts['fullName'] ?? '') ?: $authoritativeFullName;

        $prefill = [
            'name'                   => $regFull !== '' ? $regFull : $prefillName,
            'first_name'             => $regFirst,
            'middle_name'            => $regMiddle,
            'last_name'              => $regLast,
            'suffix'                 => $regSuffix,
            'registered_full_name'   => $regFull !== '' ? $regFull : $prefillName,
            'registered_first_name'  => $regFirst,
            'registered_middle_name' => $regMiddle,
            'registered_last_name'   => $regLast,
            'registered_suffix'      => $regSuffix,
            'date_of_birth'          => $prefillDob,
            'age'                    => $prefillAge !== null ? $prefillAge : '',
            'sex'                    => $prefillSex,
            'civil_status'           => $prefillCivil,
            'place_of_birth'         => $prefillPob,
            'guardian_name'          => $prefillGuardian,
            'permanent_address'      => $prefillAddress,
            'email_address'          => $prefillEmail,
            'cellphone_number'       => $prefillPhone,
        ];

        if (!$sheet) {
            jsonSuccess([
                'exists'    => false,
                'sheet'     => null,
                'prefill'   => $prefill,
                'studentId' => $studentProfileId
            ]);
        }

        // Fill empty personal fields cleanly from registered profile/user metadata if missing on sheet
        if ($regFull !== '') {
            $sheet['name'] = $regFull;
        } elseif ($prefillName !== '') {
            $sheet['name'] = $prefillName;
        }
        if ($cleanField($sheet['date_of_birth'] ?? '') === '' && $prefillDob !== '') $sheet['date_of_birth'] = $prefillDob;
        if (empty($sheet['age']) && $prefillAge !== null) $sheet['age'] = $prefillAge;
        if ($cleanField($sheet['sex'] ?? '') === '' && $prefillSex !== '') $sheet['sex'] = $prefillSex;
        if ($cleanField($sheet['civil_status'] ?? '') === '' && $prefillCivil !== '') $sheet['civil_status'] = $prefillCivil;
        if ($cleanField($sheet['place_of_birth'] ?? '') === '' && $prefillPob !== '') $sheet['place_of_birth'] = $prefillPob;
        if ($cleanField($sheet['permanent_address'] ?? '') === '' && $prefillAddress !== '') $sheet['permanent_address'] = $prefillAddress;
        if ($cleanField($sheet['guardian_name'] ?? '') === '' && $prefillGuardian !== '') $sheet['guardian_name'] = $prefillGuardian;
        if ($cleanField($sheet['email_address'] ?? '') === '' && $prefillEmail !== '') $sheet['email_address'] = $prefillEmail;
        if ($cleanField($sheet['cellphone_number'] ?? '') === '' && $prefillPhone !== '') $sheet['cellphone_number'] = $prefillPhone;

        jsonSuccess([
            'exists'    => true,
            'sheet'     => $sheet,
            'prefill'   => $prefill,
            'studentId' => $studentProfileId
        ]);
    }

    if ($method === 'POST') {
        $studentProfileId = $resolveProfileId();
        if (!$studentProfileId) {
            jsonError('Could not resolve student account to associate information sheet.', 400);
        }

        $firstNameIn = formatFormalTitleCase((string)($input['first_name'] ?? ($input['firstName'] ?? '')));
        $middleNameIn = formatFormalTitleCase((string)($input['middle_name'] ?? ($input['middleName'] ?? '')));
        $lastNameIn = formatFormalTitleCase((string)($input['last_name'] ?? ($input['lastName'] ?? '')));
        $suffixIn = trim((string)($input['suffix'] ?? ''));
        if (strcasecmp($suffixIn, 'None') === 0) {
            $suffixIn = '';
        }
        $hasSplitNameInput = array_key_exists('first_name', $input) || array_key_exists('firstName', $input)
            || array_key_exists('last_name', $input) || array_key_exists('lastName', $input);

        if ($hasSplitNameInput) {
            if ($firstNameIn === '' || $lastNameIn === '') {
                jsonError('First Name and Last Name are both required on the Information Sheet.', 422);
            }
            if (preg_match('/[0-9]/', $firstNameIn) || preg_match('/[0-9]/', $lastNameIn) || ($middleNameIn !== '' && preg_match('/[0-9]/', $middleNameIn))) {
                jsonError('Student Name cannot contain numbers. Letters only.', 422);
            }
            $name = trim(implode(' ', array_filter([$firstNameIn, $middleNameIn, $lastNameIn, $suffixIn], static fn($p) => $p !== '')));
        } else {
            $name = formatFormalTitleCase($input['name'] ?? '');
            $parsedIn = resolvePersonNameParts(['fullName' => $name]);
            $firstNameIn = $parsedIn['firstName'] ?? '';
            $middleNameIn = $parsedIn['middleName'] ?? '';
            $lastNameIn = $parsedIn['lastName'] ?? '';
            $suffixIn = $parsedIn['suffix'] ?? '';
        }

        $dateOfBirth = trim($input['date_of_birth'] ?? ($input['dateOfBirth'] ?? ''));
        $age = !empty($input['age']) ? (int)$input['age'] : null;
        $placeOfBirth = formatFormalTitleCase($input['place_of_birth'] ?? ($input['placeOfBirth'] ?? ''));
        $sex = trim($input['sex'] ?? ($input['gender'] ?? ''));
        $civilStatus = trim($input['civil_status'] ?? ($input['civilStatus'] ?? ''));
        $fatherName = formatFormalTitleCase($input['father_name'] ?? ($input['fatherName'] ?? ''));
        $motherName = formatFormalTitleCase($input['mother_name'] ?? ($input['motherName'] ?? ''));
        $guardianName = formatFormalTitleCase($input['guardian_name'] ?? ($input['guardianName'] ?? ''));
        $permanentAddress = formatFormalTitleCase($input['permanent_address'] ?? ($input['permanentAddress'] ?? ''));
        $emailAddress = trim($input['email_address'] ?? ($input['emailAddress'] ?? ($input['email'] ?? '')));
        $cellphoneNumber = trim($input['cellphone_number'] ?? ($input['cellphoneNumber'] ?? ($input['contact'] ?? '')));
        $religion = formatFormalTitleCase($input['religion'] ?? '');
        $allergies = trim($input['allergies'] ?? '');
        $hobbies = trim($input['hobbies'] ?? '');
        $extracurricularActivities = trim($input['extracurricular_activities'] ?? ($input['extracurricularActivities'] ?? ''));
        $selfDescriptionWord = trim($input['self_description_word'] ?? ($input['selfDescriptionWord'] ?? ''));
        $memorableSubject = trim($input['memorable_subject'] ?? ($input['memorableSubject'] ?? ''));
        $careerPath = trim($input['career_path'] ?? ($input['careerPath'] ?? ''));
        $lifePhilosophy = trim($input['life_philosophy'] ?? ($input['lifePhilosophy'] ?? ''));
        $abroadPlans = trim($input['abroad_plans'] ?? ($input['abroadPlans'] ?? ''));
        $dreamsAmbitions = trim($input['dreams_ambitions'] ?? ($input['dreamsAmbitions'] ?? ''));
        $ambitionPlan = trim($input['ambition_plan'] ?? ($input['ambitionPlan'] ?? ''));
        $immersionExpectations = trim($input['immersion_expectations'] ?? ($input['immersionExpectations'] ?? ''));

        if ($name === '') {
            jsonError('Student Name is required on the Information Sheet.');
        }

        if (preg_match('/[0-9]/', $name)) {
            jsonError('Student Name cannot contain numbers. Letters only.', 422);
        }

        if ($fatherName !== '' && preg_match('/[0-9]/', $fatherName)) {
            jsonError("Father's Name cannot contain numbers. Letters only.", 422);
        }

        if ($motherName !== '' && preg_match('/[0-9]/', $motherName)) {
            jsonError("Mother's Name cannot contain numbers. Letters only.", 422);
        }

        if ($guardianName !== '' && preg_match('/[0-9]/', $guardianName)) {
            jsonError("Guardian's Name cannot contain numbers. Letters only.", 422);
        }

        if ($cellphoneNumber !== '' && preg_match('/[a-zA-Z]/', $cellphoneNumber)) {
            jsonError('Cellphone number cannot contain letters. Numbers only.', 422);
        }

        // Verify submitted name strictly matches the student's registered account name
        try {
            ensureStudentProfileNameColumns($pdo);
        } catch (Throwable $e) {}
        $spNameStmt = $pdo->prepare('
            SELECT sp.full_name, sp.first_name, sp.middle_name, sp.last_name, sp.suffix,
                   u.full_name AS user_full_name, u.first_name AS user_first_name,
                   u.middle_name AS user_middle_name, u.last_name AS user_last_name, u.suffix AS user_suffix
            FROM student_profiles sp
            LEFT JOIN users u ON u.id = sp.user_id
            WHERE sp.id = ? LIMIT 1
        ');
        $spNameStmt->execute([$studentProfileId]);
        $regRow = $spNameStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $existingProfileName = trim((string)($regRow['user_full_name'] ?: ($regRow['full_name'] ?? '')));

        if ($existingProfileName !== '' && strtolower($existingProfileName) !== 'guest') {
            $normPart = static function (string $s): string {
                $s = strtolower(trim($s));
                $s = preg_replace('/\s+/', ' ', $s) ?? $s;
                return rtrim($s, '.');
            };
            $hasUserSplit = trim((string)($regRow['user_first_name'] ?? '')) !== '' && trim((string)($regRow['user_last_name'] ?? '')) !== '';
            $regParsed = resolvePersonNameParts([], [
                'first_name'  => trim((string)($regRow['user_first_name'] ?: ($regRow['first_name'] ?? ''))),
                'middle_name' => $hasUserSplit
                    ? trim((string)($regRow['user_middle_name'] ?? ''))
                    : trim((string)($regRow['middle_name'] ?? '')),
                'last_name'   => trim((string)($regRow['user_last_name'] ?: ($regRow['last_name'] ?? ''))),
                'suffix'      => $hasUserSplit
                    ? trim((string)($regRow['user_suffix'] ?? ''))
                    : trim((string)($regRow['suffix'] ?? '')),
                'full_name'   => $existingProfileName,
            ]);
            $expFirst = $normPart((string)($regParsed['firstName'] ?? ''));
            $expMiddle = $normPart((string)($regParsed['middleName'] ?? ''));
            $expLast = $normPart((string)($regParsed['lastName'] ?? ''));
            $expSuffix = $normPart((string)($regParsed['suffix'] ?? ''));
            $expFull = $normPart((string)($regParsed['fullName'] ?? $existingProfileName));

            $gotFirst = $normPart($firstNameIn);
            $gotMiddle = $normPart($middleNameIn);
            $gotLast = $normPart($lastNameIn);
            $gotSuffix = $normPart($suffixIn);
            $gotFull = $normPart($name);

            $nameMatches = false;
            if ($expFirst !== '' && $expLast !== '') {
                $firstOk = ($gotFirst === $expFirst);
                $lastOk = ($gotLast === $expLast);
                $middleOk = true;
                if ($expMiddle !== '' && $gotMiddle !== '') {
                    $middleOk = ($gotMiddle === $expMiddle)
                        || (strlen($gotMiddle) === 1 && str_starts_with($expMiddle, $gotMiddle))
                        || (strlen($expMiddle) === 1 && str_starts_with($gotMiddle, $expMiddle));
                }
                $suffixOk = true;
                if ($expSuffix !== '' && $gotSuffix !== '') {
                    $suffixOk = ($gotSuffix === $expSuffix);
                }
                $nameMatches = ($firstOk && $lastOk && $middleOk && $suffixOk) || ($gotFull === $expFull);
            } else {
                $nameMatches = ($gotFull === $expFull);
            }

            if (!$nameMatches) {
                $expectedDisplay = trim((string)($regParsed['fullName'] ?: $existingProfileName));
                jsonError("The entered name does not match your registered account name ({$expectedDisplay}). Please enter your own registered first and last name to proceed.", 422);
            }
        }

        $sheetSaveName = (!empty($existingProfileName) && strtolower($existingProfileName) !== 'guest') ? $name : $name;

        $upsert = $pdo->prepare('
            INSERT INTO student_information_sheets (
                student_id, name, date_of_birth, age, place_of_birth, sex, civil_status, father_name, mother_name,
                guardian_name, permanent_address, email_address, cellphone_number, religion,
                allergies, hobbies, extracurricular_activities, self_description_word,
                memorable_subject, career_path, life_philosophy, abroad_plans,
                dreams_ambitions, ambition_plan, immersion_expectations, submitted_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP
            )
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                date_of_birth = VALUES(date_of_birth),
                age = VALUES(age),
                place_of_birth = VALUES(place_of_birth),
                sex = VALUES(sex),
                civil_status = VALUES(civil_status),
                father_name = VALUES(father_name),
                mother_name = VALUES(mother_name),
                guardian_name = VALUES(guardian_name),
                permanent_address = VALUES(permanent_address),
                email_address = VALUES(email_address),
                cellphone_number = VALUES(cellphone_number),
                religion = VALUES(religion),
                allergies = VALUES(allergies),
                hobbies = VALUES(hobbies),
                extracurricular_activities = VALUES(extracurricular_activities),
                self_description_word = VALUES(self_description_word),
                memorable_subject = VALUES(memorable_subject),
                career_path = VALUES(career_path),
                life_philosophy = VALUES(life_philosophy),
                abroad_plans = VALUES(abroad_plans),
                dreams_ambitions = VALUES(dreams_ambitions),
                ambition_plan = VALUES(ambition_plan),
                immersion_expectations = VALUES(immersion_expectations),
                submitted_at = CURRENT_TIMESTAMP
        ');

        $upsert->execute([
            $studentProfileId,
            $sheetSaveName,
            $dateOfBirth,
            $age,
            $placeOfBirth,
            $sex,
            $civilStatus,
            $fatherName,
            $motherName,
            $guardianName,
            $permanentAddress,
            $emailAddress,
            $cellphoneNumber,
            $religion,
            $allergies,
            $hobbies,
            $extracurricularActivities,
            $selfDescriptionWord,
            $memorableSubject,
            $careerPath,
            $lifePhilosophy,
            $abroadPlans,
            $dreamsAmbitions,
            $ambitionPlan,
            $immersionExpectations
        ]);

        try {
            $syncStmt = $pdo->prepare('
                UPDATE student_profiles SET
                    full_name = IF(full_name IS NULL OR full_name = "", ?, full_name),
                    dob = COALESCE(NULLIF(?, ""), dob),
                    age = COALESCE(?, age),
                    gender = COALESCE(NULLIF(?, ""), gender),
                    civil_status = COALESCE(NULLIF(?, ""), civil_status),
                    place_of_birth = COALESCE(NULLIF(?, ""), place_of_birth),
                    address = COALESCE(NULLIF(?, ""), address),
                    email = COALESCE(NULLIF(?, ""), email),
                    contact_number = COALESCE(NULLIF(?, ""), contact_number),
                    guardian = COALESCE(NULLIF(?, ""), guardian)
                WHERE id = ?
            ');
            $syncStmt->execute([
                $name,
                $dateOfBirth,
                $age,
                $sex,
                $civilStatus,
                $placeOfBirth,
                $permanentAddress,
                $emailAddress,
                $cellphoneNumber,
                $guardianName,
                $studentProfileId
            ]);
        } catch (Throwable $e) {}

        logAudit($pdo, $effectiveUsername ?: 'student', $effectiveUserId ?: null, 'Submitted Student Information Sheet', 'student_information_sheet', $studentProfileId);

        // Notify assigned teacher and host company supervisor
        try {
            $spQuery = $pdo->prepare('SELECT full_name, teacher_username, company_assignment, supervisor_id, supervisor_username, supervisor_name FROM student_profiles WHERE id = ? LIMIT 1');
            $spQuery->execute([$studentProfileId]);
            $spInfo = $spQuery->fetch(PDO::FETCH_ASSOC);

            $studentDisplayName = !empty($spInfo['full_name']) ? $spInfo['full_name'] : $sheetSaveName;
            $tUser = trim($spInfo['teacher_username'] ?? '');
            $comp = trim($spInfo['company_assignment'] ?? '');
            $supId = (int)($spInfo['supervisor_id'] ?? 0);
            $supUsername = trim((string)($spInfo['supervisor_username'] ?? ''));

            if ($comp === '' && $supId <= 0 && $supUsername === '') {
                $saStmt = $pdo->prepare('SELECT partner_name, supervisor_id, supervisor_username FROM student_assignments WHERE student_id = ? AND status IN ("assigned", "active") ORDER BY id DESC LIMIT 1');
                $saStmt->execute([$studentProfileId]);
                $saInfo = $saStmt->fetch(PDO::FETCH_ASSOC);
                if ($saInfo) {
                    $comp = trim((string)($saInfo['partner_name'] ?? ''));
                    $supId = (int)($saInfo['supervisor_id'] ?? 0);
                    $supUsername = trim((string)($saInfo['supervisor_username'] ?? ''));
                }
            }

            if (!empty($tUser)) {
                createNotification(
                    $pdo,
                    $tUser,
                    'teacher',
                    'student_info_sheet_submitted',
                    'Student Information Sheet Submitted',
                    "{$studentDisplayName} has submitted their complete Student Information Sheet.",
                    $studentProfileId
                );
            } else {
                // Notify any active teacher coordinator
                $tList = $pdo->query("SELECT username FROM users WHERE role = 'teacher' AND status = 'active' LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tList as $fallbackTeacher) {
                    createNotification($pdo, $fallbackTeacher, 'teacher', 'student_info_sheet_submitted', 'Student Information Sheet Submitted', "{$studentDisplayName} has submitted their complete Student Information Sheet.", $studentProfileId);
                }
            }
        } catch (Throwable $e) {}

        $stmt = $pdo->prepare('SELECT * FROM student_information_sheets WHERE student_id = ? LIMIT 1');
        $stmt->execute([$studentProfileId]);
        $sheet = $stmt->fetch(PDO::FETCH_ASSOC);

        jsonSuccess([
            'exists'    => true,
            'studentId' => $studentProfileId,
            'sheet'     => $sheet,
            'message'   => 'Student Information Sheet submitted successfully!'
        ]);
    }

    jsonError('Unsupported HTTP method.', 405);

} catch (Throwable $e) {
    handleDatabaseException($e instanceof PDOException ? $e : new PDOException($e->getMessage(), (int)$e->getCode()), 'Failed processing Student Information Sheet.');
}
