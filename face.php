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

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS student_faces (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id INT NOT NULL,
                username VARCHAR(50) NOT NULL,
                student_name VARCHAR(255) NOT NULL,
                face_descriptor MEDIUMTEXT NOT NULL,
                face_photo MEDIUMTEXT NULL,
                registered_by VARCHAR(50) DEFAULT 'system',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uk_username (username),
                INDEX idx_student_id (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    function computeEuclideanDistance(array $v1, array $v2): float {
        $len = min(count($v1), count($v2));
        if ($len === 0) return 1.0;
        $sum = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $diff = (float)$v1[$i] - (float)$v2[$i];
            $sum += $diff * $diff;
        }
        return sqrt($sum);
    }

    function findStudentProfile(PDO $pdo, string $username, string $studentName = '', int $studentId = 0, string $lrn = ''): ?array {
        $cleanUser = strtolower(trim($username));
        $cleanName = trim($studentName);
        $cleanLrn = trim($lrn);

        if ($studentId <= 0 && $cleanUser === '' && $cleanName === '' && $cleanLrn === '') {
            return null;
        }

        // 1. Direct ID match if known
        if ($studentId > 0) {
            $stmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.track, sp.email,
                       COALESCE(sf.face_descriptor, sp.face_descriptor) AS face_descriptor,
                       COALESCE(sf.face_photo, sp.face_photo) AS face_photo,
                       COALESCE(sf.updated_at, sp.face_registered_at) AS registered_at,
                       sf.registered_by
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                LEFT JOIN student_faces sf ON sf.student_id = sp.id
                WHERE sp.id = ?
                LIMIT 1
            ');
            $stmt->execute([$studentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 2. Direct LRN match if provided
        if ($cleanLrn !== '') {
            $stmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.track, sp.email,
                       COALESCE(sf.face_descriptor, sp.face_descriptor) AS face_descriptor,
                       COALESCE(sf.face_photo, sp.face_photo) AS face_photo,
                       COALESCE(sf.updated_at, sp.face_registered_at) AS registered_at,
                       sf.registered_by
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                LEFT JOIN student_faces sf ON sf.student_id = sp.id
                WHERE sp.lrn = ?
                ORDER BY sp.id ASC
                LIMIT 1
            ');
            $stmt->execute([$cleanLrn]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 3. Username / Email match
        if ($cleanUser !== '') {
            $stmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.track, sp.email,
                       COALESCE(sf.face_descriptor, sp.face_descriptor) AS face_descriptor,
                       COALESCE(sf.face_photo, sp.face_photo) AS face_photo,
                       COALESCE(sf.updated_at, sp.face_registered_at) AS registered_at,
                       sf.registered_by
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                LEFT JOIN student_faces sf ON sf.student_id = sp.id
                WHERE (u.username IS NOT NULL AND LOWER(u.username) = ?)
                   OR (sp.email IS NOT NULL AND sp.email != "" AND LOWER(sp.email) = ?)
                   OR (sp.lrn IS NOT NULL AND sp.lrn != "" AND LOWER(sp.lrn) = ?)
                ORDER BY sp.id ASC
                LIMIT 1
            ');
            $stmt->execute([$cleanUser, $cleanUser, $cleanUser]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 4. Full name match
        if ($cleanName !== '') {
            $stmt = $pdo->prepare('
                SELECT sp.id, sp.user_id, sp.full_name, sp.lrn, sp.track, sp.email,
                       COALESCE(sf.face_descriptor, sp.face_descriptor) AS face_descriptor,
                       COALESCE(sf.face_photo, sp.face_photo) AS face_photo,
                       COALESCE(sf.updated_at, sp.face_registered_at) AS registered_at,
                       sf.registered_by
                FROM student_profiles sp
                LEFT JOIN users u ON u.id = sp.user_id
                LEFT JOIN student_faces sf ON sf.student_id = sp.id
                WHERE LOWER(TRIM(sp.full_name)) = ?
                ORDER BY sp.id ASC
                LIMIT 1
            ');
            $stmt->execute([strtolower($cleanName)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }

        // 5. Fallback check student_faces directly if username given
        if ($cleanUser !== '') {
            $sfStmt = $pdo->prepare('SELECT * FROM student_faces WHERE LOWER(username) = ? LIMIT 1');
            $sfStmt->execute([$cleanUser]);
            $sfRow = $sfStmt->fetch(PDO::FETCH_ASSOC);
            if ($sfRow) {
                return [
                    'id' => (int)($sfRow['student_id'] ?: 0),
                    'user_id' => 0,
                    'full_name' => $sfRow['student_name'] ?: $cleanUser,
                    'lrn' => '',
                    'track' => '',
                    'email' => $sfRow['username'],
                    'face_descriptor' => $sfRow['face_descriptor'],
                    'face_photo' => $sfRow['face_photo'],
                    'registered_at' => $sfRow['updated_at'],
                    'registered_by' => $sfRow['registered_by']
                ];
            }
        }

        return null;
    }

    
    
    if ($method === 'GET') {
        $action = trim($_GET['action'] ?? '');
        $username = trim($_GET['username'] ?? '');
        $studentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;

        if ($action === 'list') {
            $stmt = $pdo->query('
                SELECT sp.id, sp.full_name, sp.lrn, sp.track, sp.email, sp.face_registered_at,
                       CASE WHEN sf.face_descriptor IS NOT NULL OR sp.face_descriptor IS NOT NULL THEN 1 ELSE 0 END AS has_face,
                       COALESCE(sf.face_photo, sp.face_photo) AS face_photo
                FROM student_profiles sp
                LEFT JOIN student_faces sf ON sf.student_id = sp.id
                ORDER BY sp.full_name ASC
            ');
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $data = array_map(function($r) {
                return [
                    'id' => (int)$r['id'],
                    'studentName' => $r['full_name'],
                    'lrn' => $r['lrn'],
                    'track' => $r['track'],
                    'email' => $r['email'],
                    'isFaceRegistered' => (bool)$r['has_face'],
                    'facePhoto' => $r['face_photo'] ? true : false,
                    'registeredAt' => $r['face_registered_at']
                ];
            }, $rows);
            jsonSuccess($data);
        }

        if ($username === '' && $studentId === 0) {
            jsonError('Username or student_id is required.');
        }

        $lrn = trim($_GET['lrn'] ?? '');
        $row = findStudentProfile($pdo, $username, '', $studentId, $lrn);

        if (!$row) {
            jsonSuccess([
                'registered' => false,
                'message' => 'No student profile found.'
            ]);
        }

        $hasDescriptor = !empty($row['face_descriptor']);
        $registeredAt = $row['registered_at'];

        jsonSuccess([
            'registered' => $hasDescriptor,
            'studentId' => (int)$row['id'],
            'studentName' => $row['full_name'],
            'username' => $username ?: $row['email'],
            'faceDescriptor' => $hasDescriptor ? json_decode($row['face_descriptor'], true) : null,
            'facePhoto' => $row['face_photo'],
            'photo' => $row['face_photo'],
            'registeredAt' => $registeredAt,
            'cooldownActive' => false,
            'unlockDate' => null,
            'unlockTimestamp' => 0
        ]);
    }

    
    
    if ($method === 'POST') {
        $input = getJsonInput();
        $action = strtolower(trim($input['action'] ?? $_GET['action'] ?? 'register'));

        if ($action === 'check_uniqueness') {
            $rawUsername = strtolower(trim($input['username'] ?? ''));
            $rawStudentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
            $newDescriptor = $input['faceDescriptor'] ?? null;
            if (empty($newDescriptor)) {
                jsonError('Face descriptor is required for uniqueness check.', 400);
            }
            if (is_string($newDescriptor)) {
                $newDescriptor = json_decode($newDescriptor, true);
            }
            if (!is_array($newDescriptor) || count($newDescriptor) === 0) {
                jsonError('Invalid face descriptor format.', 400);
            }

            $stmt = $pdo->prepare('
                SELECT sf.username, sf.student_name, sf.student_id, sf.face_descriptor
                FROM student_faces sf
                WHERE sf.face_descriptor IS NOT NULL AND sf.face_descriptor != ""
                  AND (? <= 0 OR sf.student_id != ?)
                  AND (? = "" OR LOWER(sf.username) != ?)
            ');
            $stmt->execute([$rawStudentId, $rawStudentId, $rawUsername, $rawUsername]);
            $allFaces = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $threshold = 0.50; 
            $matchFound = false;
            $matchStudent = null;

            foreach ($allFaces as $existing) {
                if (empty($existing['face_descriptor'])) continue;
                $storedDesc = json_decode($existing['face_descriptor'], true);
                if (!is_array($storedDesc) || count($storedDesc) === 0) continue;
                $dist = computeEuclideanDistance($newDescriptor, $storedDesc);
                if ($dist <= $threshold) {
                    $matchFound = true;
                    $matchStudent = $existing['student_name'] ?: 'another student';
                    break;
                }
            }

            if ($matchFound) {
                jsonSuccess([
                    'isDuplicate' => true,
                    'matchedStudent' => $matchStudent,
                    'message' => 'This face is already registered to another student (' . $matchStudent . ').'
                ]);
            } else {
                jsonSuccess([
                    'isDuplicate' => false,
                    'message' => 'Face is unique. Proceed with registration.'
                ]);
            }
        }

        if ($action === 'register' || $action === 'enroll') {
            $rawUsername = strtolower(trim($input['username'] ?? ''));
            $rawStudentName = trim($input['studentName'] ?? '');
            $rawStudentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
            $rawLrn = trim($input['lrn'] ?? '');
            $faceDescriptor = $input['faceDescriptor'] ?? null;
            $facePhoto = trim($input['facePhoto'] ?? '');
            $registeredBy = strtolower(trim($input['registeredBy'] ?? 'student'));

            if ($rawUsername === '' && $rawStudentName === '' && $rawStudentId <= 0 && $rawLrn === '') {
                jsonError('Student identifier (ID, username, LRN, or name) is required for registration.', 400);
            }
            if (empty($faceDescriptor)) {
                jsonError('Face descriptor vector is required for registration.', 400);
            }

            $descriptorJson = is_string($faceDescriptor) ? $faceDescriptor : json_encode($faceDescriptor);
            $descArr = is_string($faceDescriptor) ? json_decode($faceDescriptor, true) : $faceDescriptor;

            $student = findStudentProfile($pdo, $rawUsername, $rawStudentName, $rawStudentId, $rawLrn);
            $studentId = $student ? (int)$student['id'] : $rawStudentId;
            $studentName = $student ? $student['full_name'] : ($rawStudentName ?: $rawUsername);
            $username = $rawUsername ?: ($student['email'] ?? 'student');

            if (is_array($descArr) && count($descArr) > 0) {
                $sfAllStmt = $pdo->prepare('
                    SELECT sf.username, sf.student_name, sf.student_id, sf.face_descriptor
                    FROM student_faces sf
                    WHERE sf.face_descriptor IS NOT NULL AND sf.face_descriptor != ""
                      AND (? <= 0 OR sf.student_id != ?)
                      AND (? = "" OR LOWER(sf.username) != ?)
                ');
                $sfAllStmt->execute([$studentId, $studentId, strtolower($username), strtolower($username)]);
                $allSF = $sfAllStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($allSF as $sf) {
                    if (empty($sf['face_descriptor'])) continue;
                    $sd = json_decode($sf['face_descriptor'], true);
                    if (!is_array($sd) || count($sd) === 0) continue;
                    $d = computeEuclideanDistance($descArr, $sd);
                    if ($d <= 0.50) {
                        $dupName = $sf['student_name'] ?: 'another student';
                        jsonError("This face is already registered to another student ({$dupName}).", 409);
                    }
                }
            }

            if ($studentId > 0) {
                try {
                    $updateProfile = $pdo->prepare('
                        UPDATE student_profiles
                        SET face_descriptor = ?, face_photo = ?, photo = COALESCE(?, photo), face_registered_at = CURRENT_TIMESTAMP
                        WHERE id = ?
                    ');
                    $updateProfile->execute([$descriptorJson, $facePhoto ?: null, $facePhoto ?: null, $studentId]);
                } catch (Throwable $spErr) {
                    try {
                        $updateProfileFallback = $pdo->prepare('
                            UPDATE student_profiles
                            SET face_descriptor = ?, face_photo = ?, photo = COALESCE(?, photo)
                            WHERE id = ?
                        ');
                        $updateProfileFallback->execute([$descriptorJson, $facePhoto ?: null, $facePhoto ?: null, $studentId]);
                    } catch (Throwable $ignored) {}
                }
            }

            if (!empty($facePhoto)) {
                try {
                    $userId = !empty($student['user_id']) ? (int)$student['user_id'] : 0;
                    if ($userId > 0) {
                        $updateUser = $pdo->prepare('
                            UPDATE users
                            SET photo = ?
                            WHERE id = ? AND role = "student"
                        ');
                        $updateUser->execute([$facePhoto, $userId]);
                    } elseif (!empty($username)) {
                        $updateUser = $pdo->prepare('
                            UPDATE users
                            SET photo = ?
                            WHERE username = ? AND role = "student"
                        ');
                        $updateUser->execute([$facePhoto, $username]);
                    }
                } catch (Throwable $ignored) {}
            }

            $upsertFace = $pdo->prepare('
                INSERT INTO student_faces (student_id, username, student_name, face_descriptor, face_photo, registered_by)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    student_id = VALUES(student_id),
                    student_name = VALUES(student_name),
                    face_descriptor = VALUES(face_descriptor),
                    face_photo = VALUES(face_photo),
                    registered_by = VALUES(registered_by),
                    updated_at = CURRENT_TIMESTAMP
            ');
            $upsertFace->execute([$studentId, $username, $studentName, $descriptorJson, $facePhoto ?: null, $registeredBy]);

            $verifyFace = $pdo->prepare('SELECT id, updated_at FROM student_faces WHERE student_id = ? OR username = ? LIMIT 1');
            $verifyFace->execute([$studentId, $username]);
            $faceRecord = $verifyFace->fetch(PDO::FETCH_ASSOC);

            if (!$faceRecord) {
                jsonError('Failed to persist face registration in database.', 500);
            }

            try {
                logAudit($pdo, $username, $studentId, 'FACE_REGISTERED', 'biometrics', $studentId, 'success', "Face successfully registered for {$studentName} by {$registeredBy}");
            } catch (Throwable $ignored) {}

            jsonSuccess([
                'registered' => true,
                'studentId' => $studentId,
                'studentName' => $studentName,
                'username' => $username,
                'registeredBy' => $registeredBy,
                'facePhoto' => $facePhoto ?: null,
                'photo' => $facePhoto ?: null,
                'registeredAt' => $faceRecord['updated_at'] ?? date('Y-m-d H:i:s'),
                'message' => 'Face registered successfully.'
            ]);
        }

        if ($action === 'verify' || $action === 'match') {
            $rawUsername = trim($input['username'] ?? '');
            $rawStudentName = trim($input['studentName'] ?? '');
            $rawStudentId = (int)($input['studentId'] ?? ($input['student_id'] ?? 0));
            $rawLrn = trim($input['lrn'] ?? '');
            $scannedDescriptor = $input['faceDescriptor'] ?? null;

            if (empty($scannedDescriptor)) {
                jsonError('Scanned face descriptor is required for verification.');
            }

            if (is_string($scannedDescriptor)) {
                $scannedDescriptor = json_decode($scannedDescriptor, true);
            }

            if (!is_array($scannedDescriptor)) {
                jsonError('Invalid face descriptor format.');
            }

            $row = findStudentProfile($pdo, $rawUsername, $rawStudentName, $rawStudentId, $rawLrn);

            if (!$row || empty($row['face_descriptor'])) {
                jsonError('Student face is not registered yet. Please register your face in your Profile first.', 404);
            }

            $storedDescriptor = json_decode($row['face_descriptor'], true);
            if (!is_array($storedDescriptor)) {
                jsonError('Stored face data is corrupted. Please re-register your face in your Profile.', 500);
            }

            $distance = computeEuclideanDistance($scannedDescriptor, $storedDescriptor);
            $threshold = 0.50;

            // 80% to 100% Match Continuous Scaling:
            // For matching faces (distance <= 0.50), confidence scales continuously between 80.0% and 100.0%.
            // For distance > 0.50, confidence falls below 80.0% and verification is rejected.
            if ($distance <= $threshold) {
                $confidence = round(80.0 + ((0.50 - $distance) / 0.50) * 20.0, 1);
                $confidence = min(100.0, max(80.0, $confidence));
                $isMatch = true;
            } else {
                $confidence = round(max(0.0, 80.0 - (($distance - 0.50) / 0.50) * 80.0), 1);
                $isMatch = false;
            }

            $studentId = (int)$row['id'];
            $studentName = $row['full_name'];

            if ($isMatch && $confidence >= 80.0) {
                logAudit($pdo, $rawUsername ?: $row['email'], $studentId, 'FACE_CAPTURE_MATCH_SUCCESS', 'biometrics', $studentId, 'success', "Face matched with {$confidence}% match (Distance: {$distance})");
                jsonSuccess([
                    'match' => true,
                    'studentId' => $studentId,
                    'studentName' => $studentName,
                    'distance' => round($distance, 4),
                    'confidence' => $confidence,
                    'message' => "Face recognized ✓ ({$confidence}% match)"
                ]);
            } else {
                logAudit($pdo, $rawUsername ?: $row['email'], $studentId, 'FACE_CAPTURE_MATCH_FAILED', 'biometrics', $studentId, 'failed', "Face match failed with {$confidence}% match (80% minimum required. Distance: {$distance})");
                jsonError("Face match was {$confidence}% (minimum 80% match required from registered profile). Face not recognized. Please face the camera directly with good lighting and try again.", 401, [
                    'match' => false,
                    'confidence' => $confidence,
                    'distance' => round($distance, 4)
                ]);
            }
        }

        jsonError('Invalid action specified.');
    }

    jsonError('Method not allowed.', 405);

} catch (Throwable $e) {
    jsonError('Server error: ' . $e->getMessage(), 500);
}
