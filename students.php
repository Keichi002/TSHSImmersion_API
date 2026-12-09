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

try {
    $pdo = getConnection();
    ensureStudentProfileNameColumns($pdo);
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN shift_start_time TIME NOT NULL DEFAULT '08:00:00' AFTER company_assignment"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN semester VARCHAR(20) NOT NULL DEFAULT '1st Semester'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN strand VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN monitor_id INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN monitor_username VARCHAR(50) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN monitor_name VARCHAR(255) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN job_description TEXT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE student_profiles ADD COLUMN job_title VARCHAR(255) NULL"); } catch (Throwable $e) {}
    $method = $_SERVER['REQUEST_METHOD'];
    $rawInput = getJsonInput();
    if ($method === 'POST') {
        $override = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? ($_GET['_method'] ?? ($rawInput['_method'] ?? ''));
        if (!empty($override)) {
            $method = strtoupper(trim($override));
        } elseif (isset($_GET['id']) || (isset($rawInput['id']) && (int)$rawInput['id'] > 0 && empty($rawInput['action_create']))) {
            $method = 'PATCH';
        }
    }

    requireAuth();

    if ($method === 'GET') {
        
        if (isset($_GET['me']) && $_GET['me'] == '1') {
            $actor = actorFromRequest(getJsonInput());
            $sessionUser = null;
            if (!empty($actor['username']) && $actor['username'] !== 'guest') {
                $sessionUser = $actor;
            } else {
                $sessionUser = getCurrentUserSession();
            }
            if (!$sessionUser) {
                $qUser = trim($_GET['username'] ?? '');
                $qId = (int)($_GET['userId'] ?? ($_GET['user_id'] ?? 0));
                if ($qUser !== '' || $qId > 0) {
                    $stmtU = $pdo->prepare('SELECT id, username, email, full_name, role, status, company_assignment, section_assignment, photo FROM users WHERE id = ? OR username = ? LIMIT 1');
                    $stmtU->execute([$qId, $qUser]);
                    $sessionUser = $stmtU->fetch(PDO::FETCH_ASSOC);
                }
            }
            if (!$sessionUser) {
                jsonError('Your account has been deleted or removed. You have been logged out.', 403, [
                    'code' => 'ACCOUNT_DELETED',
                    'forceLogout' => true,
                    'accountStatus' => 'deleted'
                ]);
            }
            $role = strtolower($sessionUser['role'] ?? '');
            if ($role !== 'student') {
                jsonError('Only student accounts can use this endpoint.', 403);
            }
            $authUsername = $sessionUser['username'] ?? '';
            $authUserId = (int)($sessionUser['id'] ?? ($sessionUser['userId'] ?? 0));
            $liveDbStudent = lookupUserByUsernameOrId($pdo, $authUsername, $authUserId);
            if (!$liveDbStudent || strtolower(trim((string)($liveDbStudent['role'] ?? ''))) !== 'student') {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION = [];
                    @session_destroy();
                }
                jsonError('Your student account has been deleted. You have been logged out.', 403, [
                    'code' => 'ACCOUNT_DELETED',
                    'forceLogout' => true,
                    'accountStatus' => 'deleted'
                ]);
            }
            if (strtolower(trim((string)($liveDbStudent['status'] ?? 'active'))) !== 'active') {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION = [];
                    @session_destroy();
                }
                jsonError('Your student account has been deactivated. You have been logged out.', 403, [
                    'code' => 'ACCOUNT_DEACTIVATED',
                    'forceLogout' => true,
                    'accountStatus' => $liveDbStudent['status'] ?? 'inactive'
                ]);
            }
            $authUserId = (int)$liveDbStudent['id'];
            $authUsername = $liveDbStudent['username'];
            $authEmail = $liveDbStudent['email'] ?? ($sessionUser['email'] ?? '');
            $authFullName = $liveDbStudent['full_name'] ?? ($sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? ''));

            $row = null;
            if ($authUserId > 0) {
                $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
                $stmt->execute([$authUserId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$row && $authEmail !== '') {
                $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE (user_id IS NULL OR user_id = 0) AND LOWER(email) = LOWER(?) ORDER BY id DESC LIMIT 1');
                $stmt->execute([$authEmail]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && $authUserId > 0) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$authUserId, $row['id']]);
                    $row['user_id'] = $authUserId;
                }
            }

            if (!$row && $authFullName !== '') {
                $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE (user_id IS NULL OR user_id = 0) AND LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
                $stmt->execute([$authFullName]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && $authUserId > 0) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$authUserId, $row['id']]);
                    $row['user_id'] = $authUserId;
                }
            }

            if (!$row && $authUsername !== '') {
                $stmt2 = $pdo->prepare('
                    SELECT sp.* FROM student_profiles sp
                    INNER JOIN users u ON (u.email = sp.email OR u.full_name = sp.full_name OR u.id = sp.user_id)
                    WHERE (sp.user_id IS NULL OR sp.user_id = 0) AND (u.username = ? OR u.id = ?)
                    LIMIT 1
                ');
                $stmt2->execute([$authUsername, $authUserId]);
                $row = $stmt2->fetch(PDO::FETCH_ASSOC);
                if ($row && $authUserId > 0) {
                    $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$authUserId, $row['id']]);
                    $row['user_id'] = $authUserId;
                }
            }

            if (!$row && $authUserId > 0) {
                $lrn = $sessionUser['lrn'] ?? ('123' . str_pad((string)$authUserId, 9, '0', STR_PAD_LEFT));
                $track = $sessionUser['track'] ?? 'TVL-ICT';
                $section = $sessionUser['section'] ?? 'A';
                $company = $sessionUser['companyAssignment'] ?? ($sessionUser['company'] ?? null);
                $ins = $pdo->prepare('
                    INSERT INTO student_profiles (user_id, full_name, lrn, track, section, school_year, company_assignment, email, status)
                    VALUES (?, ?, ?, ?, ?, "2026-2027", ?, ?, "active")
                ');
                $ins->execute([
                    $authUserId,
                    $authFullName ?: $authUsername,
                    $lrn,
                    $track,
                    $section,
                    $company,
                    $authEmail ?: "{$authUsername}@tshs.edu.ph"
                ]);
                $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? LIMIT 1');
                $stmt->execute([$authUserId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if ($row) {
                $sfCheck = $pdo->prepare('SELECT face_photo, face_descriptor, updated_at FROM student_faces WHERE (student_id = ? AND student_id > 0) OR (username = ? AND username != "") LIMIT 1');
                $sfCheck->execute([(int)$row['id'], $authUsername]);
                $sfRow = $sfCheck->fetch(PDO::FETCH_ASSOC);
                if ($sfRow) {
                    if (empty($row['face_photo']) && !empty($sfRow['face_photo'])) {
                        $row['face_photo'] = $sfRow['face_photo'];
                    }
                    if (empty($row['face_descriptor']) && !empty($sfRow['face_descriptor'])) {
                        $row['face_descriptor'] = $sfRow['face_descriptor'];
                    }
                }
                if (empty($row['photo']) && $authUserId > 0) {
                    $uPhotoStmt = $pdo->prepare('SELECT photo FROM users WHERE id = ? LIMIT 1');
                    $uPhotoStmt->execute([$authUserId]);
                    $uPhoto = $uPhotoStmt->fetchColumn();
                    if (!empty($uPhoto)) {
                        $row['photo'] = $uPhoto;
                    }
                }
                $row['portal_username'] = $authUsername;
                $row['has_face_registered'] = (!empty($row['face_descriptor']) || (!empty($sfRow['face_descriptor']))) ? 1 : 0;

                // Enrich with active placement / assigned partner company & supervisor/coordinator details for Student Profile
                $saFallback = null;
                try {
                    $saStmt = $pdo->prepare('SELECT partner_id, partner_name, job_title, job_description, supervisor_id, supervisor_username, supervisor_name FROM student_assignments WHERE student_id = ? AND COALESCE(status, "assigned") IN ("assigned", "active") ORDER BY id DESC LIMIT 1');
                    $saStmt->execute([(int)$row['id']]);
                    $saFallback = $saStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($saFallback) {
                        if (empty($row['partner_id']) && !empty($saFallback['partner_id'])) {
                            $row['partner_id'] = (int)$saFallback['partner_id'];
                        }
                        if (trim((string)($row['company_assignment'] ?? '')) === '' && !empty($saFallback['partner_name'])) {
                            $row['company_assignment'] = $saFallback['partner_name'];
                        }
                        if (trim((string)($row['job_title'] ?? '')) === '' && !empty($saFallback['job_title'])) {
                            $row['job_title'] = $saFallback['job_title'];
                        }
                        if (trim((string)($row['job_description'] ?? '')) === '' && !empty($saFallback['job_description'])) {
                            $row['job_description'] = $saFallback['job_description'];
                        }
                        if (empty($row['supervisor_id']) && !empty($saFallback['supervisor_id'])) {
                            $row['supervisor_id'] = (int)$saFallback['supervisor_id'];
                        }
                        if (trim((string)($row['supervisor_username'] ?? '')) === '' && !empty($saFallback['supervisor_username'])) {
                            $row['supervisor_username'] = $saFallback['supervisor_username'];
                        }
                        if (trim((string)($row['supervisor_name'] ?? '')) === '' && !empty($saFallback['supervisor_name'])) {
                            $row['supervisor_name'] = $saFallback['supervisor_name'];
                        }
                    }
                } catch (Throwable $e) {}

                $compName = trim((string)($row['company_assignment'] ?? ''));
                $ptPid = (int)($row['partner_id'] ?? 0);
                if ($ptPid > 0 || ($compName !== '' && !in_array(strtolower($compName), ['not assigned', 'unassigned', 'none', 'null'], true))) {
                    try {
                        $ptStmt = $pdo->prepare('SELECT id, company_name, industry_sector, industry_type, address, contact_person, contact_position, contact_number, email FROM partners WHERE (? > 0 AND id = ?) OR (? != "" AND LOWER(TRIM(company_name)) = LOWER(TRIM(?))) LIMIT 1');
                        $ptStmt->execute([$ptPid, $ptPid, $compName, $compName]);
                        $ptRow = $ptStmt->fetch(PDO::FETCH_ASSOC);
                        if ($ptRow) {
                            if ($compName === '' && !empty($ptRow['company_name'])) {
                                $row['company_assignment'] = $ptRow['company_name'];
                                $compName = $ptRow['company_name'];
                            }
                            if (empty($row['partner_id']) && !empty($ptRow['id'])) {
                                $row['partner_id'] = (int)$ptRow['id'];
                            }
                            $row['company_name'] = $ptRow['company_name'] ?? $compName;
                            $row['company_address'] = trim((string)($row['company_address'] ?? '')) ?: ($ptRow['address'] ?? '');
                            $row['industry_sector'] = trim((string)($row['industry_sector'] ?? '')) ?: ($ptRow['industry_sector'] ?: ($ptRow['industry_type'] ?? ''));
                            $row['company_contact_person'] = trim((string)($row['company_contact_person'] ?? '')) ?: ($ptRow['contact_person'] ?? '');
                            $row['company_contact_position'] = trim((string)($row['company_contact_position'] ?? '')) ?: ($ptRow['contact_position'] ?? '');
                            $row['company_contact'] = trim((string)($row['company_contact'] ?? '')) ?: ($ptRow['contact_number'] ?: ($ptRow['email'] ?? ''));
                            $row['company_email'] = $ptRow['email'] ?? '';
                        }
                    } catch (Throwable $e) {}
                }

                if (trim((string)($row['job_title'] ?? '')) === '' || trim((string)($row['job_description'] ?? '')) === '') {
                    try {
                        $jdStmt = $pdo->prepare('SELECT job_title, job_description FROM student_job_descriptions WHERE student_id = ? ORDER BY updated_at DESC LIMIT 1');
                        $jdStmt->execute([(int)$row['id']]);
                        $jdRow = $jdStmt->fetch(PDO::FETCH_ASSOC);
                        if ($jdRow) {
                            if (trim((string)($row['job_title'] ?? '')) === '' && !empty($jdRow['job_title'])) {
                                $row['job_title'] = $jdRow['job_title'];
                            }
                            if (trim((string)($row['job_description'] ?? '')) === '' && !empty($jdRow['job_description'])) {
                                $row['job_description'] = $jdRow['job_description'];
                            }
                        }
                    } catch (Throwable $e) {}
                }

                if (empty($row['shift_start_time']) || empty($row['shift_end_time'])) {
                    try {
                        $settStmt = $pdo->query('SELECT shift_start_time, shift_end_time FROM system_settings ORDER BY id ASC LIMIT 1');
                        $settRow = $settStmt ? $settStmt->fetch(PDO::FETCH_ASSOC) : null;
                        if ($settRow) {
                            if (empty($row['shift_start_time']) && !empty($settRow['shift_start_time'])) {
                                $row['shift_start_time'] = $settRow['shift_start_time'];
                            }
                            if (empty($row['shift_end_time']) && !empty($settRow['shift_end_time'])) {
                                $row['shift_end_time'] = $settRow['shift_end_time'];
                            }
                        }
                    } catch (Throwable $e) {}
                }

                try {
                    $supIdVal = (int)($row['supervisor_id'] ?? 0);
                    $supUserVal = trim((string)($row['supervisor_username'] ?? ''));
                    $supRow = null;
                    if ($supIdVal > 0 || $supUserVal !== '') {
                        $supStmt = $pdo->prepare('SELECT full_name, username, contact_number, email FROM users WHERE ((? > 0 AND id = ?) OR (? != "" AND LOWER(TRIM(username)) = LOWER(TRIM(?)))) AND role = "supervisor" LIMIT 1');
                        $supStmt->execute([$supIdVal, $supIdVal, $supUserVal, $supUserVal]);
                        $supRow = $supStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$supRow && $compName !== '' && !in_array(strtolower($compName), ['not assigned', 'unassigned', 'none', 'null'], true)) {
                        $supStmt2 = $pdo->prepare('SELECT full_name, username, contact_number, email FROM users WHERE role = "supervisor" AND LOWER(TRIM(COALESCE(company_assignment, ""))) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1');
                        $supStmt2->execute([$compName]);
                        $supRow = $supStmt2->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if ($supRow) {
                        $row['supervisor_name'] = trim((string)($row['supervisor_name'] ?? '')) ?: ($supRow['full_name'] ?: ($supRow['username'] ?? ''));
                        $row['workplace_supervisor'] = $row['supervisor_name'];
                        $row['supervisor_contact'] = trim((string)($row['supervisor_contact'] ?? '')) ?: ($supRow['contact_number'] ?: ($supRow['email'] ?? ''));
                        $row['supervisor_email'] = $supRow['email'] ?? '';
                    }
                } catch (Throwable $e) {}

                if (empty($row['workplace_supervisor']) && !empty($row['company_contact_person'])) {
                    $row['workplace_supervisor'] = $row['company_contact_person'];
                }
                if (empty($row['supervisor_contact']) && !empty($row['company_contact'])) {
                    $row['supervisor_contact'] = $row['company_contact'];
                }

                try {
                    $teaIdVal = (int)($row['teacher_id'] ?? 0);
                    $teaUserVal = trim((string)($row['teacher_username'] ?? ''));
                    if (empty($row['teacher_name']) && ($teaIdVal > 0 || $teaUserVal !== '')) {
                        $teaStmt = $pdo->prepare('SELECT full_name FROM users WHERE (? > 0 AND id = ?) OR (? != "" AND LOWER(TRIM(username)) = LOWER(TRIM(?))) LIMIT 1');
                        $teaStmt->execute([$teaIdVal, $teaIdVal, $teaUserVal, $teaUserVal]);
                        $teaNameResolved = $teaStmt->fetchColumn();
                        if ($teaNameResolved) {
                            $row['teacher_name'] = $teaNameResolved;
                        }
                    }
                } catch (Throwable $e) {}

                $hydratedMe = hydrateStudentEffectiveMonitors($pdo, [$row]);
                $row = $hydratedMe[0] ?? $row;
                $enrichedMe = attachEvaluationEligibilityToStudentRows($pdo, [$row]);
                $row = $enrichedMe[0] ?? $row;
            }

            jsonSuccess($row ? [$row] : []);
        }

        $enrichedSelect = '
            SELECT 
                sp.*,
                COALESCE(NULLIF(pt.company_name, ""), NULLIF(sp.company_assignment, "")) AS company_name,
                pt.address AS company_address,
                COALESCE(NULLIF(pt.industry_sector, ""), pt.industry_type) AS industry_sector,
                pt.contact_person AS company_contact_person,
                COALESCE(NULLIF(pt.contact_number, ""), NULLIF(pt.email, "")) AS company_contact,
                pt.email AS company_email,
                COALESCE(
                    NULLIF(sp.email, ""),
                    (SELECT sri.email FROM student_roster_imports sri
                     WHERE ((sp.lrn != "" AND sri.lrn = sp.lrn) OR LOWER(TRIM(sri.full_name)) = LOWER(TRIM(sp.full_name)))
                       AND sri.email IS NOT NULL AND sri.email != ""
                     ORDER BY sri.id DESC LIMIT 1),
                    NULLIF(u.email, ""),
                    ""
                ) AS email,
                COALESCE(
                    NULLIF(u.username, ""),
                    (SELECT u2.username FROM users u2
                     WHERE u2.role = "student"
                       AND ((sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(u2.email)) = LOWER(TRIM(sp.email)))
                            OR LOWER(TRIM(u2.full_name)) = LOWER(TRIM(sp.full_name)))
                     ORDER BY u2.id DESC LIMIT 1)
                ) AS portal_username,
                COALESCE(sp.user_id, (
                    SELECT u3.id FROM users u3
                    WHERE u3.role = "student"
                      AND ((sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(u3.email)) = LOWER(TRIM(sp.email)))
                           OR LOWER(TRIM(u3.full_name)) = LOWER(TRIM(sp.full_name)))
                    ORDER BY u3.id DESC LIMIT 1
                )) AS user_id,
                COALESCE(NULLIF(sp.supervisor_name, ""), NULLIF(sup_u.full_name, ""), pt.contact_person) AS supervisor_name,
                COALESCE(NULLIF(sp.supervisor_username, ""), sup_u.username) AS supervisor_username,
                COALESCE(NULLIF(sp.monitor_name, ""), mon_u.full_name) AS monitor_name,
                COALESCE(NULLIF(sp.monitor_username, ""), mon_u.username) AS monitor_username,
                COALESCE(NULLIF(sup_u.contact_number, ""), NULLIF(sup_u.email, ""), NULLIF(pt.contact_number, ""), pt.email) AS supervisor_contact,
                sup_u.email AS supervisor_email,
                COALESCE(NULLIF(sp.photo, ""), NULLIF(u.photo, ""), NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS photo,
                COALESCE(NULLIF(sp.face_photo, ""), NULLIF(sf.face_photo, "")) AS face_photo,
                COALESCE(NULLIF(sp.contact_number, ""), NULLIF(sis.cellphone_number, ""), NULLIF(u.contact_number, "")) AS contact_number,
                COALESCE(NULLIF(sp.address, ""), NULLIF(sis.permanent_address, "")) AS address,
                COALESCE(NULLIF(sp.guardian, ""), NULLIF(sis.guardian_name, ""), NULLIF(sis.father_name, ""), NULLIF(sis.mother_name, "")) AS guardian,
                COALESCE(NULLIF(sp.dob, ""), NULLIF(sis.date_of_birth, "")) AS dob,
                sis.id AS sis_id,
                sis.cellphone_number AS sis_cellphone,
                sis.permanent_address AS sis_address,
                sis.guardian_name AS sis_guardian,
                sis.career_path AS sis_career_path,
                sis.immersion_expectations AS sis_expectations,
                sis.hobbies AS sis_hobbies,
                sis.allergies AS sis_allergies,
                sis.submitted_at AS sis_submitted_at,
                CASE WHEN sis.id IS NOT NULL THEN 1 ELSE 0 END AS has_info_sheet,
                CASE WHEN sf.face_descriptor IS NOT NULL OR sp.face_descriptor IS NOT NULL THEN 1 ELSE 0 END AS has_face_registered,
                COALESCE(sf.face_descriptor, sp.face_descriptor) AS face_descriptor,
                COALESCE(sf.updated_at, sp.face_registered_at) AS face_registered_at
            FROM student_profiles sp
            LEFT JOIN users u ON (u.id = sp.user_id AND u.role = "student")
            LEFT JOIN users sup_u ON (sup_u.id = sp.supervisor_id)
            LEFT JOIN users mon_u ON (mon_u.id = sp.monitor_id)
            LEFT JOIN partners pt ON (
                pt.id = sp.partner_id
                OR (sp.company_assignment IS NOT NULL AND TRIM(sp.company_assignment) != "" AND LOWER(TRIM(pt.company_name)) = LOWER(TRIM(sp.company_assignment)))
            )
            LEFT JOIN student_information_sheets sis ON (
                sis.student_id = sp.id
                OR LOWER(TRIM(sis.name)) = LOWER(TRIM(sp.full_name))
                OR (sp.email IS NOT NULL AND sp.email != "" AND LOWER(TRIM(sis.email_address)) = LOWER(TRIM(sp.email)))
            )
            LEFT JOIN student_faces sf ON (sf.student_id = sp.id OR (u.username IS NOT NULL AND sf.username = u.username))
        ';

        $id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0);
        $name = trim($_GET['name'] ?? ($_GET['fullName'] ?? ($_GET['full_name'] ?? '')));
        $lrn = trim($_GET['lrn'] ?? '');
        $username = trim($_GET['username'] ?? '');
        $email = trim($_GET['email'] ?? '');
        $teacherUser = trim($_GET['teacher_username'] ?? ($_GET['teacher'] ?? ''));
        $teacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
        $teacherName = trim($_GET['teacher_name'] ?? ($_GET['teacherName'] ?? ''));
        $company = trim($_GET['company'] ?? ($_GET['company_assignment'] ?? ''));

        if ($id > 0 || $name !== '' || $lrn !== '' || $username !== '' || $email !== '') {
            $whereClause = [];
            $whereParams = [];
            if ($id > 0) {
                $whereClause[] = '(sp.id = ? OR sp.user_id = ?)';
                $whereParams[] = $id;
                $whereParams[] = $id;
            }
            if ($name !== '') {
                $whereClause[] = '(LOWER(TRIM(sp.full_name)) = LOWER(TRIM(?)) OR sp.full_name = ? OR LOWER(TRIM(u.full_name)) = LOWER(TRIM(?)))';
                $whereParams[] = $name;
                $whereParams[] = $name;
                $whereParams[] = $name;
            }
            if ($lrn !== '') {
                $whereClause[] = 'sp.lrn = ?';
                $whereParams[] = $lrn;
            }
            if ($username !== '') {
                $whereClause[] = '(u.username = ? OR sp.email = ? OR sp.email LIKE ?)';
                $whereParams[] = $username;
                $whereParams[] = $username;
                $whereParams[] = "{$username}@%";
            }
            if ($email !== '') {
                $whereClause[] = '(sp.email = ? OR u.email = ?)';
                $whereParams[] = $email;
                $whereParams[] = $email;
            }

            $sql = $enrichedSelect . ' WHERE ' . implode(' AND ', $whereClause) . ' GROUP BY sp.id LIMIT 1';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($whereParams);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row = hydrateStudentEffectiveMonitors($pdo, [$row])[0] ?? $row;
                $enrichedRows = attachEvaluationEligibilityToStudentRows($pdo, [$row]);
                jsonSuccess($enrichedRows);
            } else {
                jsonSuccess([]);
            }
        }

        if ($teacherId > 0 || $teacherUser !== '' || $teacherName !== '') {
            $allowedTeacherRosterRoles = ['teacher', 'admin', 'adviser', 'monitor', 'coordinator', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor'];
            $sessionUser = getCurrentUserSession();
            $sessionRole = strtolower(trim($sessionUser['role'] ?? ''));
            if (!$sessionUser || !in_array($sessionRole, $allowedTeacherRosterRoles, true)) {
                $actor = actorFromRequest(getJsonInput());
                $actorUsername = trim((string)($actor['username'] ?? ''));
                $actorId = (int)($actor['userId'] ?? 0);
                if (($actorUsername !== '' && strtolower($actorUsername) !== 'guest') || $actorId > 0) {
                    $dbActor = lookupUserByUsernameOrId($pdo, $actorUsername, $actorId);
                    if ($dbActor && in_array(strtolower(trim($dbActor['role'] ?? '')), $allowedTeacherRosterRoles, true)) {
                        $sessionUser = [
                            'id'       => (int)$dbActor['id'],
                            'username' => $dbActor['username'],
                            'role'     => strtolower(trim($dbActor['role']))
                        ];
                        $sessionRole = $sessionUser['role'];
                    }
                }
            }
            if (!$sessionUser || !in_array($sessionRole, $allowedTeacherRosterRoles, true)) {
                jsonError('Not authorized to view this roster.', 403);
            }

            $targetTeacherCtx = resolveTeacherMonitorContext($pdo, $teacherId, $teacherUser, $sessionUser);
            if ($targetTeacherCtx['id'] <= 0 && $teacherId <= 0 && $teacherUser === '' && $teacherName === '') {
                $targetTeacherCtx['id'] = (int)($sessionUser['id'] ?? 0);
                $targetTeacherCtx['username'] = trim((string)($sessionUser['username'] ?? ''));
            }
            $effectiveTeacherId = $targetTeacherCtx['id'] > 0 ? (int)$targetTeacherCtx['id'] : $teacherId;
            $effectiveTeacherUser = $targetTeacherCtx['username'] !== '' ? $targetTeacherCtx['username'] : $teacherUser;
            $effectiveTeacherName = $targetTeacherCtx['fullName'] !== '' ? $targetTeacherCtx['fullName'] : $teacherName;
            $teacherSection = $targetTeacherCtx['section'];
            $teacherTrack = $targetTeacherCtx['track'];
            // Only fall back to $sessionRole when the target teacher could not be resolved from DB;
            // prevents another browser tab's monitor PHPSESSID from overriding an adviser's roster view.
            $isStrictMonitorRole = ($targetTeacherCtx['id'] > 0)
                ? (bool)$targetTeacherCtx['isMonitor']
                : ($targetTeacherCtx['isMonitor'] || in_array($sessionRole, ['monitor', 'teacher_monitor', 'teacher monitor'], true));
            $requestedScope = strtolower(trim((string)($_GET['scope'] ?? ($_GET['view'] ?? ''))));

            if ($isStrictMonitorRole) {
                [$monScopeSql, $monScopeParams] = buildStudentMonitorScopeSql('sp', $targetTeacherCtx, $pdo);
                $stmt = $pdo->prepare($enrichedSelect . "
                    WHERE {$monScopeSql}
                    AND (sp.full_name != ? OR ? = \"\")
                    GROUP BY sp.id
                    ORDER BY sp.full_name ASC
                ");
                $execParams = array_merge($monScopeParams, [$effectiveTeacherName, $effectiveTeacherName]);
                $stmt->execute($execParams);
                $rows = hydrateStudentEffectiveMonitors($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
                jsonSuccess(attachEvaluationEligibilityToStudentRows($pdo, $rows));
            }

            $sectionMatchSql = '((sp.teacher_id IS NULL OR sp.teacher_id = 0 OR sp.teacher_id = ?) AND (TRIM(COALESCE(sp.teacher_username, \'\')) = \'\' OR LOWER(TRIM(sp.teacher_username)) = LOWER(TRIM(?))) AND ? != \'\' AND LOWER(TRIM(COALESCE(sp.section, \'\'))) = LOWER(TRIM(?)) AND (? = \'\' OR LOWER(REPLACE(TRIM(COALESCE(NULLIF(TRIM(sp.strand), \'\'), TRIM(sp.track), \'\')), \' \', \'\')) = LOWER(REPLACE(TRIM(?), \' \', \'\')) OR LOWER(REPLACE(TRIM(COALESCE(sp.track, \'\')), \' \', \'\')) = LOWER(REPLACE(TRIM(?), \' \', \'\'))))';
            [$monFallbackSql, $monFallbackParams] = buildStudentMonitorScopeSql('sp', $targetTeacherCtx, $pdo);

            $monitoringScopeExtraSql = '';
            $monitoringScopeExtraParams = [];
            if ($requestedScope === 'monitoring') {
                // Monitoring scope: only students whose assigned monitor is this teacher.
                $monitoringScopeExtraSql = " AND ({$monFallbackSql})";
                $monitoringScopeExtraParams = $monFallbackParams;
            }

            $stmt = $pdo->prepare($enrichedSelect . "
                WHERE (
                    (sp.teacher_id = ? AND sp.teacher_id > 0) 
                    OR (sp.teacher_username IS NOT NULL AND TRIM(sp.teacher_username) != '' AND LOWER(TRIM(sp.teacher_username)) = LOWER(TRIM(?)))
                    OR (? != '' AND (sp.teacher_name LIKE ? OR sp.teacher_name = ?))
                    OR ({$monFallbackSql})
                    OR {$sectionMatchSql}
                )
                {$monitoringScopeExtraSql}
                AND (sp.full_name != ? OR ? = '')
                GROUP BY sp.id
                ORDER BY sp.full_name ASC
            ");
            $execParams = array_merge(
                [
                    $effectiveTeacherId,
                    $effectiveTeacherUser,
                    $effectiveTeacherName,
                    "%{$effectiveTeacherName}%",
                    $effectiveTeacherName,
                ],
                $monFallbackParams,
                [
                    $effectiveTeacherId,
                    $effectiveTeacherUser,
                    $teacherSection,
                    $teacherSection,
                    $teacherTrack,
                    $teacherTrack,
                    $teacherTrack,
                ],
                $monitoringScopeExtraParams,
                [$effectiveTeacherName, $effectiveTeacherName]
            );
            $stmt->execute($execParams);
            $rows = hydrateStudentEffectiveMonitors($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
            jsonSuccess(attachEvaluationEligibilityToStudentRows($pdo, $rows));
        }

        $supervisorId = isset($_GET['supervisor_id']) ? (int)$_GET['supervisor_id'] : (isset($_GET['supervisorId']) ? (int)$_GET['supervisorId'] : 0);
        $supervisorUsername = trim($_GET['supervisor_username'] ?? ($_GET['supervisorUsername'] ?? ($_GET['supervisor'] ?? '')));

        $sessionUser = getCurrentUserSession();
        if ($sessionUser && strtolower($sessionUser['role'] ?? '') === 'supervisor') {
            if ($supervisorId <= 0 && !empty($sessionUser['id'])) {
                $supervisorId = (int)$sessionUser['id'];
            }
            if ($supervisorUsername === '' && !empty($sessionUser['username'])) {
                $supervisorUsername = $sessionUser['username'];
            }
        }

        if ($supervisorId > 0 || $supervisorUsername !== '') {
            $supCompany = $company;
            if ($supCompany === '') {
                try {
                    if ($supervisorId > 0) {
                        $scStmt = $pdo->prepare('SELECT company_assignment FROM users WHERE id = ? LIMIT 1');
                        $scStmt->execute([$supervisorId]);
                    } else {
                        $scStmt = $pdo->prepare('SELECT company_assignment FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
                        $scStmt->execute([$supervisorUsername]);
                    }
                    $supCompany = trim((string)($scStmt->fetchColumn() ?: ''));
                } catch (Throwable $e) {}
            }

            $supWhere = [];
            $supParams = [];
            if ($supervisorId > 0) {
                $supWhere[] = '(sp.supervisor_id = ? OR sp.id IN (SELECT sa.student_id FROM student_assignments sa WHERE sa.supervisor_id = ? AND COALESCE(sa.status, "assigned") != "withdrawn" AND (TRIM(COALESCE(sp.company_assignment, "")) = "" OR LOWER(TRIM(COALESCE(sp.company_assignment, ""))) = LOWER(TRIM(COALESCE(sa.partner_name, ""))))))';
                $supParams[] = $supervisorId;
                $supParams[] = $supervisorId;
            }
            if ($supervisorUsername !== '') {
                $supWhere[] = '(LOWER(TRIM(COALESCE(sp.supervisor_username, ""))) = LOWER(TRIM(?)) OR sp.id IN (SELECT sa.student_id FROM student_assignments sa WHERE LOWER(TRIM(COALESCE(sa.supervisor_username, ""))) = LOWER(TRIM(?)) AND COALESCE(sa.status, "assigned") != "withdrawn" AND (TRIM(COALESCE(sp.company_assignment, "")) = "" OR LOWER(TRIM(COALESCE(sp.company_assignment, ""))) = LOWER(TRIM(COALESCE(sa.partner_name, ""))))))';
                $supParams[] = $supervisorUsername;
                $supParams[] = $supervisorUsername;
            }
            if ($supCompany !== '') {
                $supWhere[] = 'LOWER(TRIM(COALESCE(sp.company_assignment, ""))) = LOWER(TRIM(?))';
                $supParams[] = $supCompany;
            }
            $stmt = $pdo->prepare($enrichedSelect . '
                WHERE (' . implode(' OR ', $supWhere) . ')
                AND (u.id IS NOT NULL OR sp.user_id IS NOT NULL)
                GROUP BY sp.id
                ORDER BY sp.full_name ASC
            ');
            $stmt->execute($supParams);
            $rows = hydrateStudentEffectiveMonitors($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
            jsonSuccess(attachEvaluationEligibilityToStudentRows($pdo, $rows));
        }

        if ($company !== '') {
            $stmt = $pdo->prepare($enrichedSelect . '
                WHERE LOWER(TRIM(COALESCE(sp.company_assignment, ""))) = LOWER(TRIM(?))
                AND (u.id IS NOT NULL OR sp.user_id IS NOT NULL)
                GROUP BY sp.id
                ORDER BY sp.full_name ASC
            ');
            $stmt->execute([$company]);
            $rows = hydrateStudentEffectiveMonitors($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
            jsonSuccess(attachEvaluationEligibilityToStudentRows($pdo, $rows));
        }

        $schoolYearFilter = trim($_GET['school_year'] ?? ($_GET['schoolYear'] ?? ''));
        $semesterFilter   = trim($_GET['semester'] ?? '');
        $sectionFilter    = trim($_GET['section'] ?? '');
        $strandFilter     = trim($_GET['strand'] ?? ($_GET['track'] ?? ''));

        $query = $enrichedSelect . ' WHERE 1=1';
        $params = [];
        if ($schoolYearFilter !== '' && $schoolYearFilter !== 'all') {
            $query .= ' AND sp.school_year = ?';
            $params[] = $schoolYearFilter;
        }
        if ($semesterFilter !== '' && $semesterFilter !== 'all') {
            $query .= ' AND sp.semester = ?';
            $params[] = $semesterFilter;
        }
        if ($sectionFilter !== '' && $sectionFilter !== 'all') {
            $query .= ' AND sp.section = ?';
            $params[] = $sectionFilter;
        }
        if ($strandFilter !== '' && $strandFilter !== 'all') {
            $query .= ' AND (sp.track = ? OR sp.strand = ?)';
            $params[] = $strandFilter;
            $params[] = $strandFilter;
        }
        $query .= ' GROUP BY sp.id ORDER BY sp.full_name ASC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = hydrateStudentEffectiveMonitors($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
        jsonSuccess(attachEvaluationEligibilityToStudentRows($pdo, $rows));
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $nameParts = resolvePersonNameParts($input);
        $fullName = $nameParts['fullName'];
        $firstName = $nameParts['firstName'];
        $middleName = $nameParts['middleName'];
        $lastName = $nameParts['lastName'];
        $suffix = $nameParts['suffix'];
        $lrn = trim($input['lrn'] ?? '');
        $rawTrack = trim((string)($input['track'] ?? ''));
        $rawSection = trim((string)($input['section'] ?? ''));
        $track = $rawTrack !== '' ? $rawTrack : 'TVL-ICT';
        $section = $rawSection !== '' ? $rawSection : 'A';
        $schoolYear = trim($input['schoolYear'] ?? ($input['school_year'] ?? '2026-2027'));
        $companyAssignment = trim($input['companyAssignment'] ?? ($input['company_assignment'] ?? ''));
        $contactNumber = trim($input['contactNumber'] ?? ($input['contact_number'] ?? ($input['contact'] ?? '')));
        $email = trim($input['email'] ?? '');

        // Prevent contact number from absorbing email or vice-versa
        if ($contactNumber !== '' && strpos($contactNumber, '@') !== false) {
            if ($email === '') {
                $email = $contactNumber;
            }
            $contactNumber = '';
        }
        if ($email !== '' && !strpos($email, '@') && preg_match('/^[0-9\-\+\s\(\)]+$/', $email)) {
            if ($contactNumber === '') {
                $contactNumber = $email;
            }
            $email = '';
        }
        $dob = trim($input['dob'] ?? ($input['birthDate'] ?? ($input['birthdate'] ?? '')));
        $ageRaw = trim((string)($input['age'] ?? ''));
        $age = ($ageRaw !== '' && preg_match('/^\d{1,3}$/', $ageRaw)) ? (int)$ageRaw : null;
        $placeOfBirth = trim($input['placeOfBirth'] ?? ($input['place_of_birth'] ?? ''));
        $gender = trim($input['gender'] ?? '');
        $civilStatus = trim($input['civilStatus'] ?? ($input['civil_status'] ?? ''));
        $address = trim($input['address'] ?? '');
        $guardian = trim($input['guardian'] ?? ($input['parent'] ?? ''));
        $guardianContact = trim($input['guardianContact'] ?? ($input['guardian_contact'] ?? ''));
        $photo = trim($input['photo'] ?? '');
        $teacherId = isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : ($actor['role'] === 'teacher' ? $actor['userId'] : null));
        $teacherUsername = trim($input['teacherUsername'] ?? ($input['teacher_username'] ?? ($actor['role'] === 'teacher' ? $actor['username'] : '')));
        $teacherName = trim($input['teacherName'] ?? ($input['teacher_name'] ?? ($actor['role'] === 'teacher' ? ($actor['displayName'] ?? $actor['username']) : '')));

        if ($fullName === '' || $lrn === '') {
            jsonError('First name, last name, and LRN are required.');
        }

        if (preg_match('/[0-9]/', $fullName) || preg_match('/[0-9]/', $firstName) || preg_match('/[0-9]/', $middleName) || preg_match('/[0-9]/', $lastName)) {
            jsonError('Student name fields cannot contain numbers. Letters and spaces only.', 422);
        }

        if (!preg_match('/^[0-9]{12}$/', $lrn)) {
            jsonError('LRN must be a 12-digit number (digits only).', 422);
        }

        if ($teacherId > 0) {
            $tCheck = $pdo->prepare('SELECT id, full_name, username, section_assignment, track FROM users WHERE id = ?');
            $tCheck->execute([$teacherId]);
            $tRow = $tCheck->fetch();
            if ($tRow) {
                $teacherId = (int)$tRow['id'];
                $teacherName = $tRow['full_name'];
                $teacherUsername = $tRow['username'];
                // Inherit teacher section and track only when not explicitly supplied
                if ($rawSection === '' && !empty($tRow['section_assignment'])) {
                    $section = $tRow['section_assignment'];
                }
                if ($rawTrack === '' && !empty($tRow['track'])) {
                    $track = $tRow['track'];
                }
            } else {
                $teacherId = null;
            }
        }

        if ((!$teacherId || $teacherId <= 0) && $teacherUsername !== '') {
            $tCheck2 = $pdo->prepare('SELECT id, full_name, username, section_assignment, track FROM users WHERE username = ? OR email = ? LIMIT 1');
            $tCheck2->execute([$teacherUsername, $teacherUsername]);
            $tRow2 = $tCheck2->fetch();
            if ($tRow2) {
                $teacherId = (int)$tRow2['id'];
                $teacherName = $tRow2['full_name'];
                $teacherUsername = $tRow2['username'];
                if ($rawSection === '' && !empty($tRow2['section_assignment'])) {
                    $section = $tRow2['section_assignment'];
                }
                if ($rawTrack === '' && !empty($tRow2['track'])) {
                    $track = $tRow2['track'];
                }
            }
        }

        $userId = null;
        $uCheck = $pdo->prepare('SELECT id, username FROM users WHERE role = "student" AND (email = ? OR full_name = ?) LIMIT 1');
        $uCheck->execute([$email, $fullName]);
        $uRow = $uCheck->fetch();
        if ($uRow) {
            $userId = (int)$uRow['id'];
        }

        $syncId = trim($input['syncId'] ?? ($input['sync_id'] ?? ''));
        $allowUpdate = !empty($input['allowUpdate']) || !empty($input['update']);

        if ($syncId !== '') {
            $syncCheck = $pdo->prepare('SELECT * FROM student_profiles WHERE sync_id = ? LIMIT 1');
            $syncCheck->execute([$syncId]);
            $syncExisting = $syncCheck->fetch(PDO::FETCH_ASSOC);
            if ($syncExisting) {
                jsonSuccess([
                    'id' => (int)$syncExisting['id'],
                    'fullName' => $syncExisting['full_name'],
                    'lrn' => $syncExisting['lrn'],
                    'email' => $syncExisting['email'],
                    'alreadySynced' => true
                ]);
            }
        }

        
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

        $lrnStmt = $pdo->prepare('SELECT id, full_name, lrn, email, user_id, teacher_id, teacher_username, status, created_at FROM student_profiles WHERE lrn = ? LIMIT 1');
        $lrnStmt->execute([$lrn]);
        $lrnRow = $lrnStmt->fetch(PDO::FETCH_ASSOC);
        if ($lrnRow && $isOrphanStudentProfile($lrnRow)) {
            try {
                $pdo->prepare('DELETE FROM student_profiles WHERE id = ?')->execute([(int)$lrnRow['id']]);
            } catch (Throwable $e) {}
            $lrnRow = null;
        }
        if ($lrnRow && !$allowUpdate) {
            // Idempotency guard: if this exact student was created within the last 15 seconds, return success
            $isSameName = strtolower(trim((string)$lrnRow['full_name'])) === strtolower(trim((string)$fullName));
            $isVeryRecent = !empty($lrnRow['created_at']) && (abs(time() - strtotime($lrnRow['created_at'])) < 15);
            if ($isSameName && $isVeryRecent) {
                jsonSuccess([
                    'id' => (int)$lrnRow['id'],
                    'fullName' => $lrnRow['full_name'],
                    'lrn' => $lrn,
                    'alreadyCreated' => true
                ]);
            }

            http_response_code(409);
            jsonError('This LRN is already registered. Student already exists.', 409);
        }

        $emailRow = null;
        $reclaimedUnlinkedEmailId = 0;
        if ($email !== '') {
            $emailStmt = $pdo->prepare('SELECT id, full_name, lrn, email, user_id, teacher_id, teacher_username, status, created_at FROM student_profiles WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1');
            $emailStmt->execute([$email]);
            $emailRow = $emailStmt->fetch(PDO::FETCH_ASSOC);
            if ($emailRow && $isOrphanStudentProfile($emailRow)) {
                try {
                    $pdo->prepare('DELETE FROM student_profiles WHERE id = ?')->execute([(int)$emailRow['id']]);
                } catch (Throwable $e) {}
                $emailRow = null;
            }
            if ($emailRow && (!$lrnRow || (int)$emailRow['id'] !== (int)$lrnRow['id'])) {
                $isUnlinkedSameStudent = ((int)($emailRow['user_id'] ?? 0) <= 0)
                    && (strtolower(trim((string)$emailRow['full_name'])) === strtolower(trim((string)$fullName)));
                if ($isUnlinkedSameStudent) {
                    $reclaimedUnlinkedEmailId = (int)$emailRow['id'];
                } else {
                    http_response_code(409);
                    jsonError('This email is already registered to another student (' . $emailRow['full_name'] . ').', 409);
                }
            }
        }

        $nameStmt = $pdo->prepare('SELECT id, full_name, lrn, email, user_id, teacher_id, teacher_username, status, created_at FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) LIMIT 1');
        $nameStmt->execute([$fullName]);
        $nameRow = $nameStmt->fetch(PDO::FETCH_ASSOC);
        if ($nameRow && $isOrphanStudentProfile($nameRow)) {
            try {
                $pdo->prepare('DELETE FROM student_profiles WHERE id = ?')->execute([(int)$nameRow['id']]);
            } catch (Throwable $e) {}
            $nameRow = null;
        }
        $isSameReclaimedNameRow = ($reclaimedUnlinkedEmailId > 0 && $nameRow && (int)$nameRow['id'] === $reclaimedUnlinkedEmailId);
        if ($nameRow && (!$lrnRow || (int)$nameRow['id'] !== (int)$lrnRow['id']) && !$isSameReclaimedNameRow && !$allowUpdate) {
            http_response_code(409);
            jsonError('A student with this name already exists.', 409);
        }

        $existing = $lrnRow ?: ($nameRow ?: ($emailRow ?? null));

        if ($existing) {
            $update = $pdo->prepare('
                UPDATE student_profiles 
                SET user_id = COALESCE(?, user_id),
                    full_name = ?,
                    first_name = COALESCE(NULLIF(?, ""), first_name),
                    middle_name = COALESCE(NULLIF(?, ""), middle_name),
                    last_name = COALESCE(NULLIF(?, ""), last_name),
                    suffix = ?,
                    lrn = ?,
                    track = ?,
                    section = COALESCE(NULLIF(?, ""), section, "A"),
                    school_year = COALESCE(NULLIF(?, ""), school_year, "2026-2027"),
                    company_assignment = COALESCE(NULLIF(?, ""), company_assignment),
                    contact_number = COALESCE(NULLIF(?, ""), contact_number),
                    email = COALESCE(NULLIF(?, ""), email),
                    dob = COALESCE(NULLIF(?, ""), dob),
                    age = COALESCE(?, age),
                    place_of_birth = COALESCE(NULLIF(?, ""), place_of_birth),
                    gender = COALESCE(NULLIF(?, ""), gender),
                    civil_status = COALESCE(NULLIF(?, ""), civil_status),
                    address = COALESCE(NULLIF(?, ""), address),
                    guardian = COALESCE(NULLIF(?, ""), guardian),
                    guardian_contact = COALESCE(NULLIF(?, ""), guardian_contact),
                    photo = CASE WHEN ? = "__CLEAR__" THEN NULL ELSE COALESCE(NULLIF(?, ""), photo) END,
                    status = "active",
                    teacher_id = COALESCE(?, teacher_id),
                    teacher_username = COALESCE(?, teacher_username),
                    teacher_name = COALESCE(?, teacher_name)
                WHERE id = ?
            ');
            $update->execute([
                $userId,
                $fullName,
                $firstName,
                $middleName,
                $lastName,
                $suffix !== '' ? $suffix : null,
                $lrn,
                $track,
                $section !== '' ? $section : null,
                $schoolYear !== '' ? $schoolYear : null,
                $companyAssignment !== '' ? $companyAssignment : null,
                $contactNumber !== '' ? $contactNumber : null,
                $email !== '' ? $email : null,
                $dob !== '' ? $dob : null,
                $age,
                $placeOfBirth !== '' ? $placeOfBirth : null,
                $gender !== '' ? $gender : null,
                $civilStatus !== '' ? $civilStatus : null,
                $address !== '' ? $address : null,
                $guardian !== '' ? $guardian : null,
                $guardianContact !== '' ? $guardianContact : null,
                $photo,
                $photo,
                $teacherId ?: null,
                $teacherUsername ?: null,
                $teacherName ?: null,
                (int)$existing['id']
            ]);
            if ($photo !== '' && $userId > 0) {
                $newP = ($photo === '__CLEAR__') ? null : $photo;
                try {
                    $pdo->prepare('UPDATE users SET photo = ? WHERE id = ?')->execute([$newP, $userId]);
                } catch (Throwable $e) {}
            }
            logAudit($pdo, $actor['username'], $actor['userId'], 'Updated Student Profile - ' . $fullName, 'student_profile', (int)$existing['id']);
            jsonSuccess([
                'id' => (int)$existing['id'],
                'fullName' => $fullName,
                'firstName' => $firstName,
                'middleName' => $middleName,
                'lastName' => $lastName,
                'suffix' => $suffix,
                'lrn' => $lrn,
                'track' => $track,
                'section' => $section,
                'schoolYear' => $schoolYear ?: '2026-2027',
                'companyAssignment' => $companyAssignment,
                'email' => $email,
                'dob' => $dob,
                'birthDate' => $dob,
                'age' => $age,
                'placeOfBirth' => $placeOfBirth,
                'gender' => $gender,
                'civilStatus' => $civilStatus,
                'contactNumber' => $contactNumber,
                'teacherId' => $teacherId,
                'teacherUsername' => $teacherUsername,
                'teacherName' => $teacherName,
                'updated' => true
            ]);
        }

        purgeOrphanedDataForNewUser($pdo, 'student', [
            'userId'   => (int)($userId ?: 0),
            'username' => trim((string)($input['username'] ?? ($uRow['username'] ?? ''))),
            'email'    => $email,
            'fullName' => $fullName,
            'lrn'      => $lrn,
        ]);

        $stmt = $pdo->prepare('
            INSERT INTO student_profiles (
                user_id, full_name, first_name, middle_name, last_name, suffix, lrn, track, section, school_year, company_assignment, contact_number, email,
                dob, age, place_of_birth, gender, civil_status, address, guardian, guardian_contact, photo, teacher_id, teacher_username, teacher_name, sync_id, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $userId,
            $fullName,
            $firstName !== '' ? $firstName : null,
            $middleName !== '' ? $middleName : null,
            $lastName !== '' ? $lastName : null,
            $suffix !== '' ? $suffix : null,
            $lrn,
            $track,
            $section ?: 'A',
            $schoolYear ?: '2026-2027',
            $companyAssignment !== '' ? $companyAssignment : null,
            $contactNumber !== '' ? $contactNumber : null,
            $email !== '' ? $email : null,
            $dob !== '' ? $dob : null,
            $age,
            $placeOfBirth !== '' ? $placeOfBirth : null,
            $gender !== '' ? $gender : null,
            $civilStatus !== '' ? $civilStatus : null,
            $address !== '' ? $address : null,
            $guardian !== '' ? $guardian : null,
            $guardianContact !== '' ? $guardianContact : null,
            ($photo !== '' && $photo !== '__CLEAR__') ? $photo : null,
            $teacherId ?: null,
            $teacherUsername !== '' ? $teacherUsername : null,
            $teacherName !== '' ? $teacherName : null,
            $syncId !== '' ? $syncId : null,
            'active'
        ]);

        $id = (int) $pdo->lastInsertId();

        if ($userId && $userId > 0 && $photo !== '') {
            $newP = ($photo === '__CLEAR__') ? null : $photo;
            try {
                $pdo->prepare('UPDATE users SET photo = ? WHERE id = ?')->execute([$newP, $userId]);
            } catch (Throwable $e) {}
        }

        if ($teacherId && $lrn !== '') {
            try {
                $pdo->prepare('UPDATE student_roster_imports SET is_claimed = 1 WHERE teacher_id = ? AND (lrn = ? OR full_name = ?)')
                    ->execute([$teacherId, $lrn, $fullName]);
            } catch (Throwable $e) {}
        }

        logAudit($pdo, $actor['username'], $actor['userId'], 'Create Student Profile - ' . $fullName, 'student_profile', $id);
        jsonSuccess([
            'id' => $id,
            'userId' => $userId,
            'username' => $candUser ?? ($uRow['username'] ?? ''),
            'fullName' => $fullName,
            'firstName' => $firstName,
            'middleName' => $middleName,
            'lastName' => $lastName,
            'suffix' => $suffix,
            'lrn' => $lrn,
            'track' => $track,
            'section' => $section,
            'schoolYear' => $schoolYear ?: '2026-2027',
            'companyAssignment' => $companyAssignment,
            'email' => $email,
            'dob' => $dob,
            'birthDate' => $dob,
            'age' => $age,
            'placeOfBirth' => $placeOfBirth,
            'gender' => $gender,
            'civilStatus' => $civilStatus,
            'contactNumber' => $contactNumber,
            'teacherId' => $teacherId,
            'teacherUsername' => $teacherUsername,
            'teacherName' => $teacherName
        ]);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $input = getJsonInput();

        // Handle Reassigning Student(s) to Another Teacher Adviser
        if (!empty($input['action']) && $input['action'] === 'reassign_adviser') {
            $actor = requireAuth(['admin', 'teacher', 'adviser', 'coordinator']);
            $actorRole = strtolower(trim((string)($actor['role'] ?? '')));
            $actorSubRole = strtolower(trim((string)($actor['sub_role'] ?? ($actor['subRole'] ?? ''))));
            if ($actorRole === 'monitor' || $actorSubRole === 'monitor') {
                jsonError('Only teacher advisers and administrators can reassign students to another adviser.', 403);
            }

            $targetAdviserId = (int)($input['targetAdviserId'] ?? ($input['target_adviser_id'] ?? ($input['newTeacherId'] ?? ($input['teacherId'] ?? ($input['teacher_id'] ?? 0)))));
            $targetAdviserUsername = trim((string)($input['targetAdviserUsername'] ?? ($input['target_adviser_username'] ?? ($input['newTeacherUsername'] ?? ($input['teacherUsername'] ?? '')))));

            if ($targetAdviserId <= 0 && $targetAdviserUsername === '') {
                jsonError('Please select a target teacher adviser.', 400);
            }

            $advRow = null;
            if ($targetAdviserId > 0) {
                $advStmt = $pdo->prepare("SELECT id, username, full_name, role, sub_role, status, section_assignment, track FROM users WHERE id = ? LIMIT 1");
                $advStmt->execute([$targetAdviserId]);
                $advRow = $advStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$advRow && $targetAdviserUsername !== '') {
                $advStmt = $pdo->prepare("SELECT id, username, full_name, role, sub_role, status, section_assignment, track FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1");
                $advStmt->execute([$targetAdviserUsername]);
                $advRow = $advStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if (!$advRow) {
                jsonError('Selected target adviser was not found.', 404);
            }
            $advRole = strtolower(trim((string)($advRow['role'] ?? '')));
            $advSubRole = strtolower(trim((string)($advRow['sub_role'] ?? '')));
            $advStatus = strtolower(trim((string)($advRow['status'] ?? '')));
            if ($advStatus !== 'active') {
                jsonError('Target adviser account must be active.', 400);
            }
            if (!in_array($advRole, ['teacher', 'adviser', 'teacher_adviser', 'teacher adviser'], true) || $advSubRole === 'monitor') {
                jsonError('Target user must be an active Teacher Adviser (not a monitor-only or non-faculty account).', 400);
            }

            $newTeacherId = (int)$advRow['id'];
            $newTeacherUsername = trim((string)$advRow['username']);
            $newTeacherName = trim((string)($advRow['full_name'] ?: $newTeacherUsername));
            $newTeacherSection = trim((string)($advRow['section_assignment'] ?? ''));
            $newTeacherTrack = trim((string)($advRow['track'] ?? ''));

            $studentItems = [];
            if (!empty($input['students']) && is_array($input['students'])) {
                $studentItems = $input['students'];
            } else {
                $studentItems = [[
                    'id'       => $input['id'] ?? ($input['studentId'] ?? ($input['profileId'] ?? 0)),
                    'userId'   => $input['userId'] ?? ($input['user_id'] ?? 0),
                    'fullName' => $input['fullName'] ?? ($input['full_name'] ?? ($input['studentName'] ?? '')),
                    'lrn'      => $input['lrn'] ?? '',
                    'username' => $input['username'] ?? '',
                ]];
            }

            if (empty($studentItems)) {
                jsonError('Please select at least one student to reassign.', 400);
            }

            $reassigned = [];
            $pdo->beginTransaction();
            try {
                foreach ($studentItems as $sItem) {
                    $sProfileId = (int)($sItem['id'] ?? ($sItem['studentId'] ?? ($sItem['profileId'] ?? 0)));
                    $sUserId = (int)($sItem['userId'] ?? ($sItem['user_id'] ?? 0));
                    $sFullName = trim((string)($sItem['fullName'] ?? ($sItem['full_name'] ?? ($sItem['name'] ?? ''))));
                    $sLrn = trim((string)($sItem['lrn'] ?? ''));
                    $sUsername = trim((string)($sItem['username'] ?? ''));

                    $spRow = null;
                    if ($sProfileId > 0) {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE id = ? LIMIT 1');
                        $q->execute([$sProfileId]);
                        $spRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$spRow && $sUserId > 0) {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
                        $q->execute([$sUserId]);
                        $spRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$spRow && $sLrn !== '') {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE lrn = ? ORDER BY id DESC LIMIT 1');
                        $q->execute([$sLrn]);
                        $spRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$spRow && $sFullName !== '') {
                        $q = $pdo->prepare('SELECT * FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1');
                        $q->execute([$sFullName]);
                        $spRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    if (!$spRow) {
                        continue;
                    }

                    $spId = (int)$spRow['id'];
                    $spUserId = (int)($spRow['user_id'] ?? 0);
                    $spName = trim((string)($spRow['full_name'] ?? $sFullName));
                    $spLrn = trim((string)($spRow['lrn'] ?? $sLrn));

                    if ($newTeacherSection !== '') {
                        $pdo->prepare('
                            UPDATE student_profiles
                            SET teacher_id = ?, teacher_username = ?, teacher_name = ?, section = ?, updated_at = NOW()
                            WHERE id = ?
                        ')->execute([$newTeacherId, $newTeacherUsername, $newTeacherName, $newTeacherSection, $spId]);
                    } else {
                        $pdo->prepare('
                            UPDATE student_profiles
                            SET teacher_id = ?, teacher_username = ?, teacher_name = ?, updated_at = NOW()
                            WHERE id = ?
                        ')->execute([$newTeacherId, $newTeacherUsername, $newTeacherName, $spId]);
                    }

                    if ($spUserId > 0 && $newTeacherSection !== '') {
                        try {
                            $pdo->prepare('UPDATE users SET section_assignment = ? WHERE id = ?')->execute([$newTeacherSection, $spUserId]);
                        } catch (Throwable $e) {}
                    }

                    // Keep student's DTR and file submissions aligned with their new adviser
                    try {
                        $stuUname = $sUsername;
                        if ($stuUname === '' && $spUserId > 0) {
                            $unStmt = $pdo->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
                            $unStmt->execute([$spUserId]);
                            $stuUname = trim((string)($unStmt->fetchColumn() ?: ''));
                        }
                        if ($spId > 0 || $stuUname !== '' || $spName !== '') {
                            $pdo->prepare("
                                UPDATE dtr_records
                                SET teacher_id = ?, teacher_username = ?
                                WHERE (? > 0 AND student_id = ?)
                                   OR (? != '' AND LOWER(TRIM(COALESCE(username, ''))) = LOWER(TRIM(?)))
                                   OR (? != '' AND LOWER(TRIM(COALESCE(student_name, ''))) = LOWER(TRIM(?)))
                            ")->execute([$newTeacherId, $newTeacherUsername, $spId, $spId, $stuUname, $stuUname, $spName, $spName]);
                            $pdo->prepare("
                                UPDATE files
                                SET teacher_id = ?, teacher_username = ?
                                WHERE (? > 0 AND student_id = ?)
                                   OR (? > 0 AND user_id = ?)
                                   OR (? != '' AND LOWER(TRIM(COALESCE(student_name, ''))) = LOWER(TRIM(?)))
                            ")->execute([$newTeacherId, $newTeacherUsername, $spId, $spId, $spUserId, $spUserId, $spName, $spName]);
                        }
                    } catch (Throwable $e) {}

                    try {
                        if ($spLrn !== '' || $spName !== '') {
                            $pdo->prepare("
                                UPDATE student_roster_imports
                                SET teacher_id = ?
                                WHERE (? != '' AND lrn = ?) OR (? != '' AND LOWER(TRIM(full_name)) = LOWER(TRIM(?)))
                            ")->execute([$newTeacherId, $spLrn, $spLrn, $spName, $spName]);
                        }
                    } catch (Throwable $e) {}

                    $reassigned[] = [
                        'id' => $spId,
                        'fullName' => $spName,
                        'lrn' => $spLrn,
                        'newTeacherId' => $newTeacherId,
                        'newTeacherUsername' => $newTeacherUsername,
                        'newTeacherName' => $newTeacherName,
                        'section' => $newTeacherSection !== '' ? $newTeacherSection : ($spRow['section'] ?? '')
                    ];
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            if (empty($reassigned)) {
                jsonError('No matching student records were found to reassign.', 404);
            }

            $namesList = implode(', ', array_slice(array_column($reassigned, 'fullName'), 0, 10));
            logAudit(
                $pdo,
                $actor['username'] ?? 'teacher',
                $actor['userId'] ?? ($actor['id'] ?? null),
                'Reassigned Student Adviser',
                'student',
                null,
                'success',
                count($reassigned) . " student(s) reassigned to {$newTeacherName} (@{$newTeacherUsername}): {$namesList}"
            );

            jsonSuccess([
                'reassignedCount' => count($reassigned),
                'targetAdviser' => [
                    'id' => $newTeacherId,
                    'username' => $newTeacherUsername,
                    'fullName' => $newTeacherName,
                    'section' => $newTeacherSection,
                    'track' => $newTeacherTrack
                ],
                'students' => $reassigned
            ]);
        }

        // Handle Bulk Student Deployment
        if (!empty($input['action']) && $input['action'] === 'bulk_deploy') {
            if (empty($input['students']) || !is_array($input['students'])) {
                jsonError('Please select at least one student to deploy.', 400);
            }
            $company = trim($input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? '')));
            if ($company === '' || $company === '__UNASSIGN__' || !isMeaningfulAssignmentValue($company)) {
                jsonError('Host company assignment is required for bulk deployment.', 400);
            }
            $targetCompany = $company;
            $supervisor = resolveDeploymentParticipant($pdo, $input, 'supervisor');
            $monitor = resolveDeploymentParticipant($pdo, $input, 'monitor');

            if (!$supervisor['assigned']) {
                jsonError('Please select a workplace supervisor before deploying students.', 400);
            }
            $monitor = resolveCompanyDeploymentMonitor($pdo, $targetCompany, $monitor, $input);

            $supervisorId = $supervisor['id'];
            $supervisorUsername = $supervisor['username'];
            $supervisorName = $supervisor['name'];
            $monitorId = $monitor['id'];
            $monitorUsername = $monitor['username'];
            $monitorName = $monitor['name'];
            $placementStatus = 'assigned';

            $actor = actorFromRequest($input);
            $coordinatorId = isset($actor['id']) && (int)$actor['id'] > 0 ? (int)$actor['id'] : null;
            $coordinatorName = trim((string)($input['teacherName'] ?? ($actor['fullName'] ?? ($actor['name'] ?? ($actor['username'] ?? 'Coordinator')))));

            // Find partner_id if partner exists with this name
            $partnerId = null;
            if ($targetCompany !== null) {
                $pStmt = $pdo->prepare('SELECT id FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
                $pStmt->execute([$targetCompany]);
                $partnerId = $pStmt->fetchColumn() ?: null;
            }

            $deployedCount = 0;
            $deployedList = [];
            $pdo->beginTransaction();
            try {
                foreach ($input['students'] as $sItem) {
                    $sProfileId = (int)($sItem['id'] ?? ($sItem['profileId'] ?? 0));
                    $sFullName = trim($sItem['fullName'] ?? ($sItem['name'] ?? ''));
                    $sLrn = trim($sItem['lrn'] ?? '');
                    $sUserId = (int)($sItem['userId'] ?? 0);

                    // Locate profile
                    $spId = $sProfileId;
                    if ($spId <= 0 && $sFullName !== '') {
                        $fStmt = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1');
                        $fStmt->execute([$sFullName]);
                        $fRow = $fStmt->fetch(PDO::FETCH_ASSOC);
                        if ($fRow) {
                            $spId = (int)$fRow['id'];
                            if ($sUserId <= 0 && !empty($fRow['user_id'])) {
                                $sUserId = (int)$fRow['user_id'];
                            }
                        }
                    }
                    if ($spId <= 0 && $sLrn !== '') {
                        $lStmt = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE lrn = ? ORDER BY id ASC LIMIT 1');
                        $lStmt->execute([$sLrn]);
                        $lRow = $lStmt->fetch(PDO::FETCH_ASSOC);
                        if ($lRow) {
                            $spId = (int)$lRow['id'];
                            if ($sUserId <= 0 && !empty($lRow['user_id'])) {
                                $sUserId = (int)$lRow['user_id'];
                            }
                        }
                    }

                    if ($spId > 0) {
                        $upStmt = $pdo->prepare('
                            UPDATE student_profiles 
                            SET company_assignment = ?,
                                partner_id = ?,
                                supervisor_id = ?,
                                supervisor_username = ?,
                                supervisor_name = ?,
                                monitor_id = ?,
                                monitor_username = ?,
                                monitor_name = ?,
                                placement_status = ?,
                                updated_at = NOW()
                            WHERE id = ?
                        ');
                        $upStmt->execute([
                            $targetCompany,
                            $partnerId,
                            $supervisorId,
                            $supervisorUsername,
                            $supervisorName,
                            $monitorId,
                            $monitorUsername,
                            $monitorName,
                            $placementStatus,
                            $spId
                        ]);

                        try {
                            $saCheck = $pdo->prepare('SELECT id FROM student_assignments WHERE student_id = ? ORDER BY id DESC LIMIT 1');
                            $saCheck->execute([$spId]);
                            $existingSaId = $saCheck->fetchColumn();
                            if ($existingSaId) {
                                $saUpd = $pdo->prepare('UPDATE student_assignments SET partner_id = ?, partner_name = ?, supervisor_id = ?, supervisor_username = ?, supervisor_name = ?, monitor_id = ?, monitor_username = ?, status = "assigned", updated_at = NOW() WHERE id = ?');
                                $saUpd->execute([$partnerId, $targetCompany, $supervisorId, $supervisorUsername, $supervisorName, $monitorId, $monitorUsername, $existingSaId]);
                                $pdo->prepare('UPDATE student_assignments SET status = "withdrawn", updated_at = NOW() WHERE student_id = ? AND id != ? AND COALESCE(status, "assigned") != "withdrawn"')->execute([$spId, $existingSaId]);
                            } else {
                                $saIns = $pdo->prepare('INSERT INTO student_assignments (student_id, student_name, partner_id, partner_name, coordinator_id, coordinator_name, supervisor_id, supervisor_username, supervisor_name, monitor_id, monitor_username, status, assigned_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "assigned", CURDATE())');
                                $saIns->execute([$spId, $sFullName ?: 'Student', $partnerId, $targetCompany, $coordinatorId, $coordinatorName ?: 'Coordinator', $supervisorId, $supervisorUsername, $supervisorName, $monitorId, $monitorUsername]);
                            }
                        } catch (Throwable $saErr) {}
                    }

                    // Also update users table if linked
                    if ($sUserId > 0) {
                        $pdo->prepare('UPDATE users SET company_assignment = ? WHERE id = ?')->execute([$targetCompany, $sUserId]);
                    } elseif ($sFullName !== '') {
                        $pdo->prepare('UPDATE users SET company_assignment = ? WHERE role = "student" AND LOWER(TRIM(full_name)) = LOWER(TRIM(?))')->execute([$targetCompany, $sFullName]);
                    }

                    $deployedCount++;
                    $deployedList[] = ['profileId' => $spId, 'userId' => $sUserId, 'name' => $sFullName];
                    if ($spId > 0) {
                        notifySupervisorInfoSheetOnDeploy(
                            $pdo,
                            (int)$spId,
                            (string)$sFullName,
                            (string)$targetCompany,
                            $supervisorId ? (int)$supervisorId : null,
                            $supervisorUsername ?: null
                        );
                    }
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            try {
                $actor = actorFromRequest($input);
                $actorUser = $actor['username'] ?? 'teacher';
                $actorId = isset($actor['id']) ? (int)$actor['id'] : null;
                logAudit($pdo, $actorUser, $actorId, 'Bulk Deploy Students', 'student', null, 'success', "Deployed {$deployedCount} student(s) to {$targetCompany}");
            } catch (Throwable $e) {}

            jsonSuccess([
                'success' => true,
                'count' => $deployedCount,
                'company' => $targetCompany,
                'students' => $deployedList
            ]);
        }

        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $nameParts = resolvePersonNameParts($input);
        $fullName = $nameParts['fullName'];
        $firstName = $nameParts['firstName'];
        $middleName = $nameParts['middleName'];
        $lastName = $nameParts['lastName'];
        $suffix = $nameParts['suffix'];
        $lrn = trim($input['lrn'] ?? '');
        $hasCompanyField = array_key_exists('companyAssignment', $input) || array_key_exists('company_assignment', $input) || array_key_exists('company', $input);
        $rawCompany = trim($input['companyAssignment'] ?? ($input['company_assignment'] ?? ($input['company'] ?? '')));
        $company = $rawCompany === '__UNASSIGN__' ? '__UNASSIGN__' : formatFormalTitleCase($rawCompany);
        if (!empty($input['action']) && $input['action'] === 'deploy' && ($company === '' || $company === '__UNASSIGN__')) {
            jsonError('Please select an accredited partner industry before deploying the student.', 400);
        }
        $track = trim($input['track'] ?? '');
        $section = formatFormalTitleCase($input['section'] ?? '');
        $schoolYear = trim($input['schoolYear'] ?? ($input['school_year'] ?? ''));
        $hasContactField = array_key_exists('contactNumber', $input) || array_key_exists('contact_number', $input) || array_key_exists('contact', $input);
        $contactNumber = trim($input['contactNumber'] ?? ($input['contact_number'] ?? ($input['contact'] ?? '')));
        $hasEmailField = array_key_exists('email', $input);
        $email = trim($input['email'] ?? '');

        // Prevent contact number from absorbing email or vice-versa
        if ($contactNumber !== '' && strpos($contactNumber, '@') !== false) {
            if ($email === '') {
                $email = $contactNumber;
            }
            $contactNumber = '';
        }
        if ($email !== '' && !strpos($email, '@') && preg_match('/^[0-9\-\+\s\(\)]+$/', $email)) {
            if ($contactNumber === '') {
                $contactNumber = $email;
            }
            $email = '';
        }
        $dob = trim($input['dob'] ?? ($input['birthDate'] ?? ($input['birthdate'] ?? '')));
        $ageRaw = trim((string)($input['age'] ?? ''));
        $age = ($ageRaw !== '' && preg_match('/^\d{1,3}$/', $ageRaw)) ? (int)$ageRaw : null;
        $placeOfBirth = trim($input['placeOfBirth'] ?? ($input['place_of_birth'] ?? ''));
        $gender = trim($input['gender'] ?? '');
        $civilStatus = trim($input['civilStatus'] ?? ($input['civil_status'] ?? ''));
        $address = formatFormalTitleCase($input['address'] ?? '');
        $guardian = formatFormalTitleCase($input['guardian'] ?? ($input['parent'] ?? ''));
        $guardianContact = trim($input['guardianContact'] ?? ($input['guardian_contact'] ?? ''));
        $photo = trim($input['photo'] ?? '');
        $status = trim($input['status'] ?? '');
        $teacherId = isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : null);
        $teacherUsername = isset($input['teacherUsername']) ? trim($input['teacherUsername']) : (isset($input['teacher_username']) ? trim($input['teacher_username']) : null);
        $teacherName = isset($input['teacherName']) ? formatFormalTitleCase($input['teacherName']) : (isset($input['teacher_name']) ? formatFormalTitleCase($input['teacher_name']) : null);

        $sessionUser = getCurrentUserSession();
        $actor = actorFromRequest($input);
        $actorRole = strtolower($actor['role'] ?? '');
        $actorUsername = trim((string)($actor['username'] ?? ''));
        $actorId = (int)($actor['userId'] ?? 0);

        if (in_array($actorRole, ['teacher', 'admin', 'adviser', 'monitor'], true) && $actorUsername !== '' && $actorUsername !== 'guest') {
            $effectiveRole = $actorRole;
        } else {
            $effectiveRole = strtolower($sessionUser['role'] ?? ($actorRole ?: 'student'));
        }

        if ($effectiveRole === 'student') {
            $authUserId = (int)($sessionUser['id'] ?? $actorId);
            $authEmail = $sessionUser['email'] ?? '';
            $authUsername = $sessionUser['username'] ?? $actorUsername;
            
            $resolvedId = 0;
            // 1. If an ID was provided, verify ownership strictly
            if ($id > 0) {
                $ownerCheck = $pdo->prepare('SELECT id FROM student_profiles WHERE id = ? AND (user_id = ? OR (email != "" AND email = ?))');
                $ownerCheck->execute([$id, $authUserId, $authEmail]);
                $matchedId = $ownerCheck->fetchColumn();
                if ($matchedId) {
                    $resolvedId = (int)$matchedId;
                } else {
                    jsonError('Unauthorized: You cannot modify another student\'s record.', 403);
                }
            }

            // 2. Fallback to student profile by user_id
            if ($resolvedId <= 0 && $authUserId > 0) {
                $st = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = ? ORDER BY id DESC LIMIT 1');
                $st->execute([$authUserId]);
                $matchedId = $st->fetchColumn();
                if ($matchedId) $resolvedId = (int)$matchedId;
            }

            // 3. Fallback to email
            if ($resolvedId <= 0 && $authEmail !== '') {
                $st = $pdo->prepare('SELECT id FROM student_profiles WHERE (user_id IS NULL OR user_id = 0) AND email = ? ORDER BY id DESC LIMIT 1');
                $st->execute([$authEmail]);
                $matchedId = $st->fetchColumn();
                if ($matchedId) $resolvedId = (int)$matchedId;
            }

            if ($resolvedId > 0) {
                $id = $resolvedId;
            } else {
                jsonError('Student profile not found for this account.', 404);
            }

            // Students can only update their personal contact details and photo
            $fullName = '';
            $lrn = '';
            $track = '';
            $section = '';
            $schoolYear = '';
            $company = '';
            $status = '';
            $teacherId = null;
            $teacherUsername = null;
            $teacherName = null;
        }

        if ($id <= 0 && $fullName === '') {
            jsonError('Student ID or Full Name required.');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE id = ? OR user_id = ? ORDER BY (CASE WHEN id = ? THEN 0 ELSE 1 END) LIMIT 1');
            $stmt->execute([$id, $id, $id]);
        } else {
            $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) OR full_name = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$fullName, $fullName]);
        }
        $existing = $stmt->fetch();
        if (!$existing && !empty($input['lrn'])) {
            $stmt = $pdo->prepare('SELECT * FROM student_profiles WHERE lrn = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([trim($input['lrn'])]);
            $existing = $stmt->fetch();
        }
        if (!$existing) {
            jsonError('Student profile not found.', 404);
        }

        $targetId = (int)$existing['id'];
        $userRole = $effectiveRole;
        if ($userRole === 'student') {
            // Students can only update their personal contact details and photo
            $teacherId = null;
            $teacherUsername = null;
            $teacherName = null;
            $company = '';
            $status = '';
        } elseif ($userRole === 'teacher' || $userRole === 'adviser' || $userRole === 'monitor' || $userRole === 'coordinator') {
            // Resolve authorized teacher identity from session or verified actor payload
            $authTeacherId = 0;
            $authTeacherUser = '';
            if ($sessionUser && in_array(strtolower($sessionUser['role'] ?? ''), ['teacher', 'admin', 'adviser', 'monitor', 'coordinator'], true)) {
                $authTeacherId = (int)($sessionUser['id'] ?? 0);
                $authTeacherUser = trim((string)($sessionUser['username'] ?? ''));
            }
            if ($authTeacherId <= 0 && $actorId > 0 && in_array($actorRole, ['teacher', 'admin', 'adviser', 'monitor', 'coordinator'], true)) {
                $authTeacherId = $actorId;
                $authTeacherUser = $actorUsername;
            }
            $existingTeacherId = (int)($existing['teacher_id'] ?? 0);
            $existingTeacherUser = trim((string)($existing['teacher_username'] ?? ''));

            // In Work Immersion Industry Placement (assigning, changing or clearing partner industry, supervisor, or monitor),
            // all verified faculty/teachers/coordinators are authorized to confirm placements across the immersion roster.
            if (!$hasCompanyField && $existingTeacherId > 0 && $authTeacherId > 0 && $existingTeacherId !== $authTeacherId && $existingTeacherUser !== '' && $authTeacherUser !== '' && strtolower($existingTeacherUser) !== strtolower($authTeacherUser)) {
                jsonError('You are not authorized to update another teacher\'s student.', 403);
            }

            if ($hasCompanyField && !empty($existing['teacher_id'])) {
                // In placement mode, preserve the student's existing class adviser unless transfer_teacher is explicitly requested
                if (empty($input['transfer_teacher']) && empty($input['transferTeacher'])) {
                    $teacherId = (int)$existing['teacher_id'];
                    $teacherUsername = $existing['teacher_username'];
                    $teacherName = $existing['teacher_name'];
                }
            }

            // A teacher assigned to a section/strand cannot modify student's strand or section
            $track = '';
            $section = '';
        }

        $partnerIdToSet = $existing['partner_id'] ?? null;
        $placementStatusToSet = $existing['placement_status'] ?? ($existing['company_assignment'] ? 'assigned' : 'unassigned');

        // VALIDATION: Industry Assignment
        if ($company !== '' && $company !== '__UNASSIGN__' && $company !== ($existing['company_assignment'] ?? '')) {
            // 1. Validate that the partner industry exists and is active with valid MOA
            $partnerRecord = null;
            try {
                $pStmt = $pdo->prepare('SELECT id, company_name, slots_available, compatible_strands, is_active, moa_status, expiration_date FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
                $pStmt->execute([$company]);
                $partnerRecord = $pStmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $pe) {
                $pStmt = $pdo->prepare('SELECT id, company_name, slots_available, is_active, moa_status, expiration_date FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
                $pStmt->execute([$company]);
                $partnerRecord = $pStmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$partnerRecord) {
                jsonError("Partner industry '{$company}' does not exist in official verified school partner records.", 400);
            }
            $isDateExpired = !empty($partnerRecord['expiration_date']) && strtotime(substr((string)$partnerRecord['expiration_date'], 0, 10)) < strtotime(date('Y-m-d'));
            if (empty($partnerRecord['is_active']) || $isDateExpired) {
                jsonError("Cannot deploy student to '{$company}': The Memorandum of Agreement (MOA) is expired or inactive. Deployment is blocked.", 400);
            }

            // 2. Validate Partner Capacity Limit
            $pId = (int)$partnerRecord['id'];
            $maxSlots = (int)$partnerRecord['slots_available'];
            $occStmt = $pdo->prepare('SELECT COUNT(*) FROM student_profiles WHERE (partner_id = ? OR LOWER(TRIM(company_assignment)) = LOWER(TRIM(?))) AND id != ? AND status = "active"');
            $occStmt->execute([$pId, $partnerRecord['company_name'], $targetId]);
            $currentTaken = (int)$occStmt->fetchColumn();

            $overrideCapacity = !empty($input['override_capacity']) || !empty($input['overrideCapacity']);
            if ($maxSlots > 0 && $currentTaken >= $maxSlots && !$overrideCapacity) {
                jsonError("Cannot assign student: {$partnerRecord['company_name']} has reached its maximum capacity limit of {$maxSlots} students ({$currentTaken}/{$maxSlots} filled).", 400);
            }

            // 3. Validate Required Documents Before Assignment
            $bypassDocs = !empty($input['bypass_doc_validation']) || !empty($input['bypassDocValidation']);
            if (!$bypassDocs && $userRole !== 'admin') {
                $filesStmt = $pdo->prepare('
                    SELECT COUNT(*) FROM files 
                    WHERE (student_id = ? OR user_id = ? OR user_id = ?) 
                      AND status = "approved"
                ');
                $filesStmt->execute([$targetId, $existing['user_id'], $existing['email']]);
                $approvedCount = (int)$filesStmt->fetchColumn();
                
                if ($approvedCount < 3) {
                    jsonError("Cannot assign student to host industry: Student has not fulfilled mandatory pre-immersion clearance documents (only {$approvedCount} documents approved). All requirements must be validated prior to industry placement.", 400);
                }
            }

            $partnerIdToSet = $pId;
            $company = $partnerRecord['company_name'];
            $placementStatusToSet = 'assigned';
        } elseif ($company === '__UNASSIGN__' || $company === 'NONE') {
            $company = null;
            $partnerIdToSet = null;
            $placementStatusToSet = 'unassigned';
        }

        $hasSupervisorField = array_key_exists('supervisor_id', $input) || array_key_exists('supervisorId', $input) || array_key_exists('supervisorUsername', $input) || array_key_exists('supervisor_username', $input) || array_key_exists('supervisorName', $input) || array_key_exists('supervisor_name', $input);
        $supervisor = resolveDeploymentParticipant($pdo, $input, 'supervisor');
        $supervisorId = $supervisor['id'];
        $supervisorUsername = $supervisor['username'] ?? '';
        $supervisorName = $supervisor['name'] ?? '';

        if ($company === null) {
            $supervisorId = null;
            $supervisorUsername = null;
            $supervisorName = null;
            $hasSupervisorField = true;
            $monitorId = null;
            $monitorUsername = null;
            $monitorName = null;
            $hasMonitorField = true;
        }

        $hasMonitorField = $hasMonitorField ?? (array_key_exists('monitor_id', $input) || array_key_exists('monitorId', $input) || array_key_exists('monitorUsername', $input) || array_key_exists('monitor_username', $input) || array_key_exists('monitorName', $input) || array_key_exists('monitor_name', $input) || array_key_exists('teacherMonitor', $input));
        $monitor = ($company === null)
            ? ['id' => null, 'username' => null, 'name' => null, 'assigned' => false]
            : resolveDeploymentParticipant($pdo, $input, 'monitor');
        $monitorId = $monitor['id'];
        $monitorUsername = $monitor['username'] ?? '';
        $monitorName = $monitor['name'] ?? '';

        $isDeployAction = (!empty($input['action']) && $input['action'] === 'deploy');
        $effectiveCompanyForMonitor = ($company !== null && isMeaningfulAssignmentValue($company))
            ? $company
            : ($company === null ? '' : trim((string)($existing['company_assignment'] ?? '')));

        if ($isDeployAction && $effectiveRole !== 'student') {
            if (!isMeaningfulAssignmentValue($company)) {
                jsonError('Please select an accredited partner industry before deploying the student.', 400);
            }
            if (!$supervisor['assigned']) {
                jsonError('Please select a workplace supervisor before deploying the student.', 400);
            }
            $monitor = resolveCompanyDeploymentMonitor($pdo, $company, $monitor, $input);
            $monitorId = $monitor['id'];
            $monitorUsername = $monitor['username'] ?? '';
            $monitorName = $monitor['name'] ?? '';
            $hasSupervisorField = true;
            $hasMonitorField = true;
        } elseif ($effectiveRole !== 'student' && $hasCompanyField && isMeaningfulAssignmentValue($company) && (strcasecmp($company, trim((string)($existing['company_assignment'] ?? ''))) !== 0 || (empty($existing['monitor_id']) && trim((string)($existing['monitor_username'] ?? '')) === ''))) {
            $existingSupOk = !empty($existing['supervisor_id']) || isMeaningfulAssignmentValue($existing['supervisor_username'] ?? '') || isMeaningfulAssignmentValue($existing['supervisor_name'] ?? '');
            $effectiveSupOk = $hasSupervisorField ? $supervisor['assigned'] : $existingSupOk;
            if (!$effectiveSupOk && strcasecmp($company, trim((string)($existing['company_assignment'] ?? ''))) !== 0) {
                jsonError('Please select a workplace supervisor before deploying the student.', 400);
            }
            $monitor = resolveCompanyDeploymentMonitor($pdo, $company, $hasMonitorField ? $monitor : [], $input);
            $monitorId = $monitor['id'];
            $monitorUsername = $monitor['username'] ?? '';
            $monitorName = $monitor['name'] ?? '';
            $hasMonitorField = true;
        } elseif ($effectiveRole !== 'student' && $hasMonitorField && $company !== null) {
            if (!isMeaningfulAssignmentValue($effectiveCompanyForMonitor)) {
                if (hasSelfSentinelMonitorInput($input)) {
                    jsonError('Students cannot be auto-assigned to Adviser / Self. Select a company with an assigned monitoring teacher.', 400);
                }
                if ($monitor['assigned']) {
                    jsonError('Cannot assign a Teacher Monitor without first assigning a host partner company.', 400);
                }
            } else {
                $monitor = resolveCompanyDeploymentMonitor($pdo, $effectiveCompanyForMonitor, $monitor, $input);
                $monitorId = $monitor['id'];
                $monitorUsername = $monitor['username'] ?? '';
                $monitorName = $monitor['name'] ?? '';
            }
        }

        $upd = $pdo->prepare('
            UPDATE student_profiles 
            SET full_name = COALESCE(NULLIF(?, ""), full_name),
                first_name = COALESCE(NULLIF(?, ""), first_name),
                middle_name = COALESCE(NULLIF(?, ""), middle_name),
                last_name = COALESCE(NULLIF(?, ""), last_name),
                suffix = COALESCE(NULLIF(?, ""), suffix),
                lrn = COALESCE(NULLIF(?, ""), lrn),
                company_assignment = CASE WHEN ? = "__UNASSIGN__" OR ? IS NULL THEN NULL ELSE COALESCE(NULLIF(?, ""), company_assignment) END,
                partner_id = ?,
                placement_status = ?,
                supervisor_id = CASE WHEN ? = 1 THEN ? ELSE supervisor_id END,
                supervisor_username = CASE WHEN ? = 1 THEN ? ELSE supervisor_username END,
                supervisor_name = CASE WHEN ? = 1 THEN ? ELSE supervisor_name END,
                monitor_id = CASE WHEN ? = 1 THEN ? ELSE monitor_id END,
                monitor_username = CASE WHEN ? = 1 THEN ? ELSE monitor_username END,
                monitor_name = CASE WHEN ? = 1 THEN ? ELSE monitor_name END,
                track = COALESCE(NULLIF(?, ""), track),
                strand = COALESCE(NULLIF(?, ""), strand),
                section = COALESCE(NULLIF(?, ""), section),
                school_year = COALESCE(NULLIF(?, ""), school_year),
                contact_number = CASE WHEN ? = 1 THEN ? ELSE COALESCE(NULLIF(?, ""), contact_number) END,
                email = CASE WHEN ? = 1 THEN ? ELSE COALESCE(NULLIF(?, ""), email) END,
                dob = COALESCE(NULLIF(?, ""), dob),
                gender = COALESCE(NULLIF(?, ""), gender),
                address = COALESCE(NULLIF(?, ""), address),
                guardian = COALESCE(NULLIF(?, ""), guardian),
                guardian_contact = COALESCE(NULLIF(?, ""), guardian_contact),
                photo = CASE WHEN ? = "__CLEAR__" THEN NULL ELSE COALESCE(NULLIF(?, ""), photo) END,
                status = COALESCE(NULLIF(?, ""), status),
                teacher_id = COALESCE(?, teacher_id),
                teacher_username = COALESCE(?, teacher_username),
                teacher_name = COALESCE(?, teacher_name)
            WHERE id = ?
        ');
        $upd->execute([
            $fullName,
            $firstName,
            $middleName,
            $lastName,
            $suffix,
            $lrn,
            $company,
            $company,
            $company,
            $partnerIdToSet,
            $placementStatusToSet,
            $hasSupervisorField ? 1 : 0,
            $supervisorId,
            $hasSupervisorField ? 1 : 0,
            $supervisorUsername ?: null,
            $hasSupervisorField ? 1 : 0,
            $supervisorName ?: null,
            $hasMonitorField ? 1 : 0,
            $monitorId,
            $hasMonitorField ? 1 : 0,
            $monitorUsername ?: null,
            $hasMonitorField ? 1 : 0,
            $monitorName ?: null,
            $track,
            $track,
            $section,
            $schoolYear,
            $hasContactField ? 1 : 0,
            $contactNumber,
            $contactNumber,
            $hasEmailField ? 1 : 0,
            $email,
            $email,
            $dob,
            $gender,
            $address,
            $guardian,
            $guardianContact,
            $photo,
            $photo,
            $status,
            $teacherId,
            $teacherUsername,
            $teacherName,
            $targetId
        ]);

        if ($company !== null && !empty($company)) {
            try {
                $saCheck = $pdo->prepare('SELECT id FROM student_assignments WHERE student_id = ? ORDER BY id DESC LIMIT 1');
                $saCheck->execute([$targetId]);
                $existingSaId = $saCheck->fetchColumn();
                if ($existingSaId) {
                    $saUpd = $pdo->prepare('UPDATE student_assignments SET partner_id = ?, partner_name = ?, supervisor_id = ?, supervisor_username = ?, supervisor_name = ?, monitor_id = ?, monitor_username = ?, status = "assigned", updated_at = NOW() WHERE id = ?');
                    $saUpd->execute([$partnerIdToSet, $company, $supervisorId, $supervisorUsername, $supervisorName, $monitorId, $monitorUsername, $existingSaId]);
                    $pdo->prepare('UPDATE student_assignments SET status = "withdrawn", updated_at = NOW() WHERE student_id = ? AND id != ? AND COALESCE(status, "assigned") != "withdrawn"')->execute([$targetId, $existingSaId]);
                } else {
                    $saIns = $pdo->prepare('INSERT INTO student_assignments (student_id, student_name, partner_id, partner_name, coordinator_id, coordinator_name, supervisor_id, supervisor_username, supervisor_name, monitor_id, monitor_username, status, assigned_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "assigned", CURDATE())');
                    $saIns->execute([$targetId, $fullName ?: ($existing['full_name'] ?? 'Student'), $partnerIdToSet, $company, $teacherId ?: null, $teacherName ?: 'Coordinator', $supervisorId, $supervisorUsername, $supervisorName, $monitorId, $monitorUsername]);
                }
            } catch (Throwable $e) {}
            notifySupervisorInfoSheetOnDeploy(
                $pdo,
                (int)$targetId,
                (string)($fullName ?: ($existing['full_name'] ?? '')),
                (string)$company,
                $supervisorId ? (int)$supervisorId : null,
                $supervisorUsername ?: null
            );
        } elseif ($company === null && $hasCompanyField) {
            try {
                $saUpd = $pdo->prepare('UPDATE student_assignments SET status = "withdrawn", supervisor_id = NULL, supervisor_username = NULL, supervisor_name = NULL, monitor_id = NULL, monitor_username = NULL, updated_at = NOW() WHERE student_id = ? AND status IN ("assigned","active")');
                $saUpd->execute([$targetId]);
            } catch (Throwable $e) {}
        }

        $linkedUserId = (int)($existing['user_id'] ?? 0);
        if ($linkedUserId <= 0) {
            $targetUserStmt = $pdo->prepare('SELECT id FROM users WHERE role = "student" AND ((email = ? AND email != "") OR LOWER(TRIM(full_name)) = LOWER(TRIM(?))) LIMIT 1');
            $targetUserStmt->execute([$existing['email'] ?? '', $existing['full_name'] ?? '']);
            $foundUid = $targetUserStmt->fetchColumn();
            if ($foundUid) {
                $linkedUserId = (int)$foundUid;
                $pdo->prepare('UPDATE student_profiles SET user_id = ? WHERE id = ?')->execute([$linkedUserId, $targetId]);
            }
        }
        if ($linkedUserId > 0) {
            try {
                if ($fullName !== '') {
                    $pdo->prepare('UPDATE users SET full_name = ? WHERE id = ? AND role = "student"')->execute([$fullName, $linkedUserId]);
                }
                if ($email !== '') {
                    $pdo->prepare('UPDATE users SET email = ? WHERE id = ? AND role = "student"')->execute([$email, $linkedUserId]);
                }
                if ($hasCompanyField) {
                    $pdo->prepare('UPDATE users SET company_assignment = ? WHERE id = ? AND role = "student"')->execute([$company, $linkedUserId]);
                }
                if ($track !== '') {
                    $pdo->prepare('UPDATE users SET track = ? WHERE id = ? AND role = "student"')->execute([$track, $linkedUserId]);
                }
                if ($section !== '') {
                    $pdo->prepare('UPDATE users SET section_assignment = ? WHERE id = ? AND role = "student"')->execute([$section, $linkedUserId]);
                }
            } catch (Throwable $e) {}
        }
        if ($hasCompanyField && $linkedUserId <= 0) {
            try {
                if ($email !== '') {
                    $pdo->prepare('UPDATE users SET company_assignment = ? WHERE role = "student" AND email = ?')->execute([$company, $email]);
                }
            } catch (Throwable $e) {}
        }

        if ($photo !== '') {
            $newPhotoVal = ($photo === '__CLEAR__') ? null : $photo;
            // 1. Always update this specific profile
            try {
                $pdo->prepare('UPDATE student_profiles SET photo = ? WHERE id = ?')->execute([$newPhotoVal, $targetId]);
            } catch (Throwable $e) {}

            // 2. Update users table ONLY for this specific linked student user
            if ($linkedUserId > 0) {
                try {
                    $pdo->prepare('UPDATE users SET photo = ? WHERE id = ? AND role = "student"')->execute([$newPhotoVal, $linkedUserId]);
                } catch (Throwable $e) {}
            }

            if (isset($_SESSION['user']) && (int)($_SESSION['user']['id'] ?? 0) === $linkedUserId) {
                $_SESSION['user']['photo'] = $newPhotoVal;
            }
        }

        jsonSuccess(['id' => $targetId, 'updated' => true]);
    }

    if ($method === 'DELETE') {
        $actor = requireAuth(['teacher', 'admin']);
        $actorRole = strtolower($actor['role'] ?? '');
        if ($actorRole === 'student') {
            jsonError('Students are not authorized to delete profiles.', 403);
        }

        $input = getJsonInput();
        $batchStudents = [];
        if (isset($input['students']) && is_array($input['students'])) {
            $batchStudents = $input['students'];
        } elseif (isset($input['items']) && is_array($input['items'])) {
            $batchStudents = $input['items'];
        }

        $deleteSingleStudent = function(array $item) use ($pdo): array {
            return deleteStudentAccountCascade($pdo, [
                'profileId' => (int)($item['profileId'] ?? ($item['profile_id'] ?? ($item['id'] ?? 0))),
                'id'        => (int)($item['id'] ?? ($item['profileId'] ?? ($item['profile_id'] ?? 0))),
                'userId'    => (int)($item['userId'] ?? ($item['user_id'] ?? 0)),
                'username'  => trim((string)($item['username'] ?? '')),
                'email'     => trim((string)($item['email'] ?? '')),
                'fullName'  => trim((string)($item['name'] ?? ($item['fullName'] ?? ($item['full_name'] ?? '')))),
                'lrn'       => trim((string)($item['lrn'] ?? '')),
            ]);
        };

        if (!empty($batchStudents)) {
            $deletedCount = 0;
            $deletedItems = [];
            $pdo->beginTransaction();
            try {
                foreach ($batchStudents as $item) {
                    if (!is_array($item)) continue;
                    $sId = (int)($item['id'] ?? ($item['profileId'] ?? ($item['profile_id'] ?? 0)));
                    $sUserId = (int)($item['userId'] ?? ($item['user_id'] ?? 0));
                    $sUsername = trim((string)($item['username'] ?? ''));
                    $sName = trim((string)($item['name'] ?? ($item['fullName'] ?? ($item['full_name'] ?? ''))));
                    $sLrn = trim((string)($item['lrn'] ?? ''));
                    $sEmail = trim((string)($item['email'] ?? ''));
                    if ($sId > 0 || $sUserId > 0 || $sUsername !== '' || $sName !== '' || $sLrn !== '' || $sEmail !== '') {
                        $deletedItems[] = $deleteSingleStudent($item);
                        $deletedCount++;
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            try {
                $actorUser = $actor['username'] ?? 'teacher';
                $actorId = isset($actor['id']) ? (int)$actor['id'] : null;
                logAudit($pdo, $actorUser, $actorId, 'Bulk Delete Student Accounts', 'student', null, 'success', "Deleted {$deletedCount} student account(s)");
            } catch (Throwable $e) {}

            jsonSuccess(['deleted' => true, 'batch' => true, 'count' => $deletedCount, 'items' => $deletedItems]);
        }

        $id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($input['id'] ?? ($input['profileId'] ?? ($input['profile_id'] ?? 0)));
        $userId = isset($_GET['userId']) ? (int)$_GET['userId'] : (int)($input['userId'] ?? ($input['user_id'] ?? 0));
        $username = trim((string)($_GET['username'] ?? ($input['username'] ?? '')));
        $name = trim((string)($_GET['name'] ?? ($_GET['fullName'] ?? ($_GET['full_name'] ?? ($input['name'] ?? ($input['fullName'] ?? ($input['full_name'] ?? '')))))));
        $lrn = trim((string)($_GET['lrn'] ?? ($input['lrn'] ?? '')));
        $email = trim((string)($_GET['email'] ?? ($input['email'] ?? '')));

        if ($id <= 0 && $userId <= 0 && $username === '' && $name === '' && $lrn === '' && $email === '') {
            jsonError('Invalid student identifier. Provide ID, Username, Full Name, LRN, or Email.');
        }

        $pdo->beginTransaction();
        try {
            $result = $deleteSingleStudent([
                'id' => $id,
                'profileId' => $id,
                'userId' => $userId,
                'username' => $username,
                'name' => $name,
                'fullName' => $name,
                'lrn' => $lrn,
                'email' => $email,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $primaryId = $result['profileId'] ?: ($result['userId'] ?: $id);
        jsonSuccess(['deleted' => true, 'id' => $primaryId, 'name' => $result['name'], 'details' => $result]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    jsonError('Database error: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
