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
    ensureStudentProfileNameColumns($pdo);
    startSessionIfNeeded();

    $sessionUser = getCurrentUserSession();
    $method = $_SERVER['REQUEST_METHOD'];

    $scope = trim($_GET['scope'] ?? $_POST['scope'] ?? '');
    $isAdmin = ($sessionUser && ($sessionUser['role'] ?? '') === 'admin') || (trim($_GET['role'] ?? $_POST['role'] ?? '') === 'admin');

    if ($scope === 'all' && $isAdmin && $method === 'GET') {
        $query = trim($_GET['q'] ?? $_GET['query'] ?? $_GET['term'] ?? '');
        $lrnExact = trim($_GET['lrn'] ?? '');

        if ($lrnExact !== '') {
            $stmt = $pdo->prepare("
                SELECT 
                    sp.*, 
                    u.username AS portal_username,
                    COALESCE(sp.teacher_name, tu.full_name, 'Teacher Coordinator') AS teacher_name,
                    COALESCE(sp.teacher_username, tu.username, 'teacher') AS teacher_username,
                    COALESCE(sp.track, 'TVL-ICT') AS track,
                    COALESCE(sp.company_assignment, 'Unassigned') AS company_assignment
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                LEFT JOIN users tu ON tu.id = sp.teacher_id
                WHERE sp.lrn = ? LIMIT 1
            ");
            $stmt->execute([$lrnExact]);
            $found = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($found) {
                $hours = getSingleStudentRenderedHours($pdo, $found);
                jsonSuccess([
                    'id' => (int)$found['id'],
                    'fullName' => $found['full_name'],
                    'lrn' => $found['lrn'],
                    'email' => $found['email'] ?? '',
                    'teacherName' => $found['teacher_name'] ?? '',
                    'teacherUsername' => $found['teacher_username'] ?? '',
                    'strand' => $found['track'] ?: '',
                    'hostCompany' => $found['company_assignment'] ?: '',
                    'hoursRendered' => $hours
                ]);
            }
        }

        $sql = "
            SELECT sp.*, u.username AS portal_username,
                   COALESCE(sp.teacher_name, tu.full_name, '') AS resolved_teacher_name,
                   COALESCE(sp.teacher_username, tu.username, '') AS resolved_teacher_username
            FROM student_profiles sp
            LEFT JOIN users u ON u.id = sp.user_id
            LEFT JOIN users tu ON tu.id = sp.teacher_id
            WHERE sp.full_name LIKE ? OR sp.lrn LIKE ?
            ORDER BY sp.full_name ASC
            LIMIT 25
        ";

        $searchPattern = '%' . $query . '%';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$searchPattern, $searchPattern]);
        $spRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hoursMap = getStudentRenderedHoursMap($pdo, $spRows);

        $seenLrn = [];
        $data = [];
        foreach ($spRows as $idx => $r) {
            if (!empty($r['lrn'])) {
                $seenLrn[trim((string)$r['lrn'])] = true;
            }
            $data[] = [
                'id' => (int)$r['id'],
                'fullName' => $r['full_name'],
                'lrn' => $r['lrn'],
                'email' => $r['email'] ?? '',
                'teacherName' => $r['resolved_teacher_name'] ?? '',
                'teacherUsername' => $r['resolved_teacher_username'] ?? '',
                'strand' => $r['track'] ?? '',
                'hostCompany' => $r['company_assignment'] ?? '',
                'hoursRendered' => round((float)($hoursMap[$idx] ?? 0), 2)
            ];
        }

        if (count($data) < 25) {
            $remLimit = 25 - count($data);
            $sriStmt = $pdo->prepare("
                SELECT sri.id, sri.full_name, sri.lrn, sri.email,
                       COALESCE(u2.full_name, '') AS teacher_name,
                       COALESCE(u2.username, '') AS teacher_username
                FROM student_roster_imports sri
                LEFT JOIN users u2 ON u2.id = sri.teacher_id
                WHERE sri.full_name LIKE ? OR sri.lrn LIKE ?
                ORDER BY sri.full_name ASC
                LIMIT {$remLimit}
            ");
            $sriStmt->execute([$searchPattern, $searchPattern]);
            foreach ($sriStmt->fetchAll(PDO::FETCH_ASSOC) as $sri) {
                $sriLrn = trim((string)($sri['lrn'] ?? ''));
                if ($sriLrn !== '' && isset($seenLrn[$sriLrn])) continue;
                $data[] = [
                    'id' => (int)$sri['id'],
                    'fullName' => $sri['full_name'],
                    'lrn' => $sri['lrn'],
                    'email' => $sri['email'] ?? '',
                    'teacherName' => $sri['teacher_name'] ?? '',
                    'teacherUsername' => $sri['teacher_username'] ?? '',
                    'strand' => '',
                    'hostCompany' => '',
                    'hoursRendered' => getSingleStudentRenderedHours($pdo, $sri)
                ];
            }
        }

        jsonSuccess($data);
    }

    $teacherId = null;
    $teacherUsername = null;

    if ($sessionUser && !empty($sessionUser['id']) && ($sessionUser['role'] ?? '') !== 'admin') {
        $teacherId = (int)$sessionUser['id'];
        $teacherUsername = $sessionUser['username'] ?? '';
    }

    $input = ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') ? getJsonInput() : [];

    if (!$teacherId) {
        $reqTeacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : (isset($_GET['teacherId']) ? (int)$_GET['teacherId'] : (isset($_GET['actorId']) ? (int)$_GET['actorId'] : (isset($input['teacher_id']) ? (int)$input['teacher_id'] : (isset($input['teacherId']) ? (int)$input['teacherId'] : (isset($_POST['teacher_id']) ? (int)$_POST['teacher_id'] : 0)))));
        $reqTeacherUser = trim($_GET['teacher_username'] ?? $_GET['teacherUsername'] ?? $_GET['actorUsername'] ?? $input['teacher_username'] ?? $input['teacherUsername'] ?? $_POST['teacher_username'] ?? '');

        if ($reqTeacherId > 0) {
            $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ?');
            $stmt->execute([$reqTeacherId]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                $teacherId = (int)$u['id'];
                $teacherUsername = $u['username'];
            }
        } elseif ($reqTeacherUser !== '') {
            $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE username = ?');
            $stmt->execute([$reqTeacherUser]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                $teacherId = (int)$u['id'];
                $teacherUsername = $u['username'];
            }
        }
    }

    if (!$teacherId) {
        
        $teacherId = 2;
    }

    if ($method === 'GET') {
        $query = trim($_GET['q'] ?? $_GET['query'] ?? $_GET['term'] ?? '');
        $viewAll = isset($_GET['all']) && ($_GET['all'] === '1' || $_GET['all'] === 'true' || $_GET['all'] === 1);

        $rosterDir = __DIR__ . '/uploads/rosters';
        $metaFile = $rosterDir . "/roster_meta_{$teacherId}.json";
        $fileMeta = null;
        if (file_exists($metaFile)) {
            $rawMeta = @file_get_contents($metaFile);
            if ($rawMeta) $fileMeta = json_decode($rawMeta, true);
        }

        if ($viewAll) {
            $sql = '
                SELECT id, full_name, first_name, middle_name, last_name, lrn, email, dob, age, place_of_birth, gender, civil_status, contact_number, is_claimed, created_at 
                FROM student_roster_imports 
                WHERE teacher_id = ? 
            ';
            $params = [$teacherId];
            if ($query !== '') {
                $sql .= ' AND (full_name LIKE ? OR lrn LIKE ?)';
                $params[] = '%' . $query . '%';
                $params[] = '%' . $query . '%';
            }
            $sql .= ' ORDER BY id DESC';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $records = array_map(function ($r) {
                return [
                    'id' => (int)$r['id'],
                    'fullName' => $r['full_name'],
                    'firstName' => $r['first_name'] ?? '',
                    'middleName' => $r['middle_name'] ?? '',
                    'lastName' => $r['last_name'] ?? '',
                    'lrn' => $r['lrn'],
                    'email' => $r['email'] ?? '',
                    'birthDate' => $r['dob'] ?? '',
                    'dob' => $r['dob'] ?? '',
                    'age' => $r['age'] !== null ? (int)$r['age'] : '',
                    'placeOfBirth' => $r['place_of_birth'] ?? '',
                    'gender' => $r['gender'] ?? '',
                    'civilStatus' => $r['civil_status'] ?? '',
                    'contactNumber' => $r['contact_number'] ?? '',
                    'isClaimed' => (int)$r['is_claimed'] === 1,
                    'createdAt' => $r['created_at']
                ];
            }, $rows);

            jsonSuccess([
                'records' => $records,
                'fileMeta' => $fileMeta,
                'total' => count($records)
            ]);
        }

        $sql = '
            SELECT id, full_name, first_name, middle_name, last_name, lrn, email, dob, age, place_of_birth, gender, civil_status, contact_number, is_claimed, created_at 
            FROM student_roster_imports 
            WHERE teacher_id = ?
        ';
        $params = [$teacherId];

        if ($query !== '') {
            $sql .= ' AND (full_name LIKE ? OR lrn LIKE ?)';
            $params[] = '%' . $query . '%';
            $params[] = '%' . $query . '%';
        }

        $sql .= ' ORDER BY full_name ASC LIMIT 20';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = array_map(function ($r) {
            return [
                'id' => (int)$r['id'],
                'fullName' => $r['full_name'],
                'firstName' => $r['first_name'] ?? '',
                'middleName' => $r['middle_name'] ?? '',
                'lastName' => $r['last_name'] ?? '',
                'lrn' => $r['lrn'],
                'email' => $r['email'] ?? '',
                'birthDate' => $r['dob'] ?? '',
                'dob' => $r['dob'] ?? '',
                'age' => $r['age'] !== null ? (int)$r['age'] : '',
                'placeOfBirth' => $r['place_of_birth'] ?? '',
                'gender' => $r['gender'] ?? '',
                'civilStatus' => $r['civil_status'] ?? '',
                'contactNumber' => $r['contact_number'] ?? '',
                'isClaimed' => (int)$r['is_claimed'] === 1
            ];
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST') {
        $input = getJsonInput();
        $id = isset($input['id']) ? (int)$input['id'] : 0;
        $lrn = trim($input['lrn'] ?? '');

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE student_roster_imports SET is_claimed = 1 WHERE id = ? AND teacher_id = ?');
            $stmt->execute([$id, $teacherId]);
        } elseif ($lrn !== '') {
            $stmt = $pdo->prepare('UPDATE student_roster_imports SET is_claimed = 1 WHERE lrn = ? AND teacher_id = ?');
            $stmt->execute([$lrn, $teacherId]);
        }

        jsonSuccess(['claimed' => true]);
    }

    if ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $action = trim($_GET['action'] ?? '');
        if ($id <= 0 && $action === '') {
            $input = getJsonInput();
            $id = isset($input['id']) ? (int)$input['id'] : 0;
            $action = trim($input['action'] ?? '');
        }

        if ($action === 'clear_all' || (isset($_GET['id']) && $_GET['id'] === 'all')) {
            $stmt = $pdo->prepare('DELETE FROM student_roster_imports WHERE teacher_id = ?');
            $stmt->execute([$teacherId]);
            $deletedCount = $stmt->rowCount();

            $rosterDir = __DIR__ . '/uploads/rosters';
            if (file_exists($rosterDir . "/roster_meta_{$teacherId}.json")) {
                @unlink($rosterDir . "/roster_meta_{$teacherId}.json");
            }
            $pattern = $rosterDir . "/roster_{$teacherId}_*";
            foreach (glob($pattern) as $f) {
                @unlink($f);
            }

            logAudit($pdo, $teacherUsername, $teacherId, 'Cleared Uploaded Roster Records', 'roster_import', null, 'success', "Purged {$deletedCount} records.");

            jsonSuccess([
                'deleted' => true,
                'count' => $deletedCount,
                'message' => "All {$deletedCount} uploaded roster record(s) and file have been deleted."
            ]);
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM student_roster_imports WHERE id = ? AND teacher_id = ?');
            $stmt->execute([$id, $teacherId]);
            jsonSuccess(['deleted' => true, 'id' => $id]);
        }

        jsonError('Invalid request. Specify a valid record id or action=clear_all.', 400);
    }

    jsonError('Method not allowed.', 405);

} catch (PDOException $e) {
    jsonError('Database error during roster search: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError('Error searching roster: ' . $e->getMessage(), 500);
}
