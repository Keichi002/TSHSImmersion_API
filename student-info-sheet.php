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

        $sheet = null;
        $spMeta = [];
        if ($studentProfileId) {
            $spMetaStmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.email, sp.contact_number,
                       sp.dob, sp.age, sp.gender, sp.civil_status, sp.place_of_birth, sp.address, sp.guardian,
                       u.email AS user_email, u.contact_number AS user_contact
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                WHERE sp.id = ? LIMIT 1
            ');
            $spMetaStmt->execute([$studentProfileId]);
            $spMeta = $spMetaStmt->fetch(PDO::FETCH_ASSOC) ?: [];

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

        if (!$sheet) {
            jsonSuccess([
                'exists'    => false,
                'sheet'     => null,
                'studentId' => $studentProfileId
            ]);
        }

        // Fill empty personal fields cleanly from student_profiles metadata if missing on sheet
        if (!empty($spMeta)) {
            if (!empty($spMeta['full_name'])) {
                $sheet['name'] = $spMeta['full_name'];
            }
            if (empty($sheet['date_of_birth']) && !empty($spMeta['dob'])) $sheet['date_of_birth'] = $spMeta['dob'];
            if (empty($sheet['age']) && !empty($spMeta['age'])) $sheet['age'] = $spMeta['age'];
            if (empty($sheet['sex']) && !empty($spMeta['gender'])) $sheet['sex'] = $spMeta['gender'];
            if (empty($sheet['civil_status']) && !empty($spMeta['civil_status'])) $sheet['civil_status'] = $spMeta['civil_status'];
            if (empty($sheet['place_of_birth']) && !empty($spMeta['place_of_birth'])) $sheet['place_of_birth'] = $spMeta['place_of_birth'];
            if (empty($sheet['permanent_address']) && !empty($spMeta['address'])) $sheet['permanent_address'] = $spMeta['address'];
            if (empty($sheet['guardian_name']) && !empty($spMeta['guardian'])) $sheet['guardian_name'] = $spMeta['guardian'];
            if (empty($sheet['email_address']) && !empty($spMeta['email'])) $sheet['email_address'] = $spMeta['email'];
            if (empty($sheet['cellphone_number']) && !empty($spMeta['contact_number'])) $sheet['cellphone_number'] = $spMeta['contact_number'];
        } elseif ($studentProfileId) {
            $spNameStmt = $pdo->prepare('SELECT full_name FROM student_profiles WHERE id = ? LIMIT 1');
            $spNameStmt->execute([$studentProfileId]);
            $registeredFullName = $spNameStmt->fetchColumn();
            if (!empty($registeredFullName)) {
                $sheet['name'] = $registeredFullName;
            }
        }

        jsonSuccess([
            'exists'    => true,
            'sheet'     => $sheet,
            'studentId' => $studentProfileId
        ]);
    }

    if ($method === 'POST') {
        $studentProfileId = $resolveProfileId();
        if (!$studentProfileId) {
            jsonError('Could not resolve student account to associate information sheet.', 400);
        }

        $name = formatFormalTitleCase($input['name'] ?? '');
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

        // Preserve official registered account name if established on student profile (and not a placeholder)
        $spNameStmt = $pdo->prepare('SELECT full_name FROM student_profiles WHERE id = ? LIMIT 1');
        $spNameStmt->execute([$studentProfileId]);
        $existingProfileName = trim((string)$spNameStmt->fetchColumn());
        $sheetSaveName = (!empty($existingProfileName) && strtolower($existingProfileName) !== 'guest') ? $existingProfileName : $name;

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

            // Notify assigned workplace supervisor first (by supervisor_id / supervisor_username), then by company assignment
            $supUsers = [];
            if ($supId > 0 || $supUsername !== '') {
                $directSupStmt = $pdo->prepare("
                    SELECT username FROM users
                    WHERE role = 'supervisor' AND status = 'active'
                      AND ((? > 0 AND id = ?) OR (? != '' AND LOWER(TRIM(username)) = LOWER(TRIM(?))))
                ");
                $directSupStmt->execute([$supId, $supId, $supUsername, $supUsername]);
                $supUsers = $directSupStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (empty($supUsers) && $supUsername !== '') {
                    $supUsers = [$supUsername];
                }
            }

            if (empty($supUsers) && $comp !== '' && stripos($comp, 'unassign') === false && stripos($comp, 'not assigned') === false) {
                $supStmt = $pdo->prepare("SELECT username FROM users WHERE role = 'supervisor' AND status = 'active' AND (LOWER(TRIM(company_assignment)) = LOWER(TRIM(?)) OR company_assignment LIKE ?)");
                $supStmt->execute([$comp, "%{$comp}%"]);
                $supUsers = $supStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
            }

            $supUsers = array_values(array_unique(array_filter(array_map('trim', $supUsers))));
            foreach ($supUsers as $supUser) {
                createNotification(
                    $pdo,
                    $supUser,
                    'supervisor',
                    'student_info_sheet_submitted',
                    'Trainee Information Sheet Available',
                    "Trainee {$studentDisplayName}" . (!empty($comp) ? " ({$comp})" : "") . " has submitted their Student Information Sheet.",
                    $studentProfileId
                );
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
