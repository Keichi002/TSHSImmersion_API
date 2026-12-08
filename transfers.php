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
        CREATE TABLE IF NOT EXISTS company_transfers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_name VARCHAR(255) NOT NULL,
            username VARCHAR(50) NOT NULL,
            current_company VARCHAR(255) NULL,
            requested_company VARCHAR(255) NOT NULL,
            reason VARCHAR(255) NOT NULL,
            justification TEXT NOT NULL,
            status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
            remarks TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_username (username),
            INDEX idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $sessionUser = requireAuth(['admin', 'teacher', 'student']);
        $callerRole = strtolower($sessionUser['role'] ?? '');

        $username = trim($_GET['username'] ?? '');
        if ($callerRole === 'student') {
            $username = $sessionUser['username'];
        }

        $query = 'SELECT * FROM company_transfers';
        $params = [];

        if ($username !== '') {
            $query .= ' WHERE username = ?';
            $params[] = $username;
        }
        $query .= ' ORDER BY created_at DESC';

        $pdo->exec("DELETE FROM company_transfers WHERE username IN ('keir.variacion', 'john.flores', 'justine.villanueva', 'john.cabon', 'james.olavides') OR student_name IN ('Keir John Variacion', 'John Leo Flores', 'Justine Villanueva', 'John Jerry Cabon', 'James Justine Olavides')");

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = array_map(function($r) {
            return [
                'id' => (int)$r['id'],
                'studentName' => $r['student_name'],
                'username' => $r['username'],
                'currentCompany' => $r['current_company'],
                'newCompany' => $r['requested_company'],
                'reason' => $r['reason'],
                'justification' => $r['justification'],
                'status' => ucfirst(strtolower($r['status'])),
                'remarks' => $r['remarks'],
                'createdAt' => $r['created_at']
            ];
        }, $rows);

        jsonSuccess($data);
    }

    if ($method === 'POST') {
        $sessionUser = requireAuth(['admin', 'teacher']);
        $callerRole = strtolower($sessionUser['role'] ?? '');

        $input = getJsonInput();
        $studentName = trim($input['studentName'] ?? '');
        $username = trim($input['username'] ?? '');
        $currentCompany = trim($input['currentCompany'] ?? '');
        if (empty($currentCompany) && (!empty($studentName) || !empty($username))) {
            $cStmt = $pdo->prepare('SELECT company_assignment FROM student_profiles WHERE full_name = ? OR user_id IN (SELECT id FROM users WHERE username = ?) LIMIT 1');
            $cStmt->execute([$studentName, $username]);
            $currentCompany = trim((string)($cStmt->fetchColumn() ?: ''));
        }
        $newCompany = trim($input['newCompany'] ?? $input['requestedCompany'] ?? '');
        $reason = trim($input['reason'] ?? 'Location / Distance');
        $justification = trim($input['justification'] ?? '');

        if ($newCompany === '' || $justification === '') {
            jsonError('Target company and justification are required.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO company_transfers (student_name, username, current_company, requested_company, reason, justification, status, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $studentName,
            $username,
            $currentCompany,
            $newCompany,
            $reason,
            $justification,
            'pending',
            'Submitted for coordinator & admin review.'
        ]);
        $id = (int)$pdo->lastInsertId();

        $actor = actorFromRequest($input);
        logAudit($pdo, $username, $actor['userId'], 'Submitted Host Transfer Request', 'transfer', $id, 'success', "Requested transfer to {$newCompany}");

        createNotification(
            $pdo,
            'admin',
            'admin',
            'transfer_requested',
            'New Transfer Request',
            "{$studentName} requested a company transfer to {$newCompany}.",
            $id
        );
jsonSuccess([
            'id' => $id,
            'studentName' => $studentName,
            'newCompany' => $newCompany,
            'status' => 'Pending'
        ]);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $sessionUser = requireAuth(['admin', 'teacher']);
        $input = getJsonInput();
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
        $status = strtolower(trim($input['status'] ?? ''));
        $remarks = trim($input['remarks'] ?? '');

        if ($id <= 0 || $status === '') {
            jsonError('Transfer ID and Status are required.');
        }

        $stmt = $pdo->prepare('SELECT * FROM company_transfers WHERE id = ?');
        $stmt->execute([$id]);
        $transfer = $stmt->fetch();
        if (!$transfer) {
            jsonError('Transfer request not found.', 404);
        }

        if ($status === 'approved' && !empty($transfer['requested_company'])) {
            $studentName = $transfer['student_name'];
            $username = $transfer['username'];
            $newCompany = $transfer['requested_company'];

            $pCheck = $pdo->prepare('SELECT id, is_active, moa_status FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
            $pCheck->execute([$newCompany]);
            $pRow = $pCheck->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $moaStatus = strtolower(trim($pRow['moa_status'] ?? ''));
                if (empty($pRow['is_active']) || $moaStatus === 'expired') {
                    jsonError("Cannot approve transfer to '{$newCompany}': Partner company Memorandum of Agreement (MOA) is expired or inactive.", 400);
                }
            }

            $newPartnerId = null;
            try {
                $npStmt = $pdo->prepare('SELECT id FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
                $npStmt->execute([$newCompany]);
                $npFound = $npStmt->fetchColumn();
                if ($npFound) {
                    $newPartnerId = (int)$npFound;
                }
            } catch (Throwable $e) {}

            $newMonitor = null;
            if (function_exists('findActiveCompanyMonitors')) {
                $companyMonitors = findActiveCompanyMonitors($pdo, $newCompany);
                if (!empty($companyMonitors)) {
                    $newMonitor = $companyMonitors[0];
                }
            }

            if ($newMonitor) {
                $updStudent = $pdo->prepare('
                    UPDATE student_profiles
                    SET company_assignment = ?,
                        partner_id = ?,
                        monitor_id = ?,
                        monitor_username = ?,
                        monitor_name = ?,
                        supervisor_id = NULL,
                        supervisor_username = NULL,
                        supervisor_name = NULL
                    WHERE full_name = ? OR email LIKE ?
                ');
                $updStudent->execute([
                    $newCompany,
                    $newPartnerId,
                    !empty($newMonitor['id']) ? (int)$newMonitor['id'] : null,
                    $newMonitor['username'] ?? null,
                    $newMonitor['name'] ?? null,
                    $studentName,
                    "%{$username}%"
                ]);
                $updSa = $pdo->prepare("UPDATE student_assignments SET partner_id = ?, partner_name = ?, monitor_id = ?, monitor_username = ?, supervisor_id = NULL, supervisor_username = NULL, supervisor_name = NULL WHERE student_id IN (SELECT id FROM student_profiles WHERE full_name = ? OR email LIKE ?) AND COALESCE(status, 'assigned') != 'withdrawn'");
                $updSa->execute([
                    $newPartnerId,
                    $newCompany,
                    !empty($newMonitor['id']) ? (int)$newMonitor['id'] : null,
                    $newMonitor['username'] ?? null,
                    $studentName,
                    "%{$username}%"
                ]);
            } else {
                $updStudent = $pdo->prepare('
                    UPDATE student_profiles
                    SET company_assignment = ?,
                        partner_id = ?,
                        monitor_id = NULL,
                        monitor_username = NULL,
                        monitor_name = NULL,
                        supervisor_id = NULL,
                        supervisor_username = NULL,
                        supervisor_name = NULL
                    WHERE full_name = ? OR email LIKE ?
                ');
                $updStudent->execute([$newCompany, $newPartnerId, $studentName, "%{$username}%"]);
                $updSa = $pdo->prepare("UPDATE student_assignments SET partner_id = ?, partner_name = ?, monitor_id = NULL, monitor_username = NULL, supervisor_id = NULL, supervisor_username = NULL, supervisor_name = NULL WHERE student_id IN (SELECT id FROM student_profiles WHERE full_name = ? OR email LIKE ?) AND COALESCE(status, 'assigned') != 'withdrawn'");
                $updSa->execute([$newPartnerId, $newCompany, $studentName, "%{$username}%"]);
            }
        }

        $upd = $pdo->prepare('UPDATE company_transfers SET status = ?, remarks = ? WHERE id = ?');
        $upd->execute([$status, $remarks, $id]);

        $actor = actorFromRequest($input);
        logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, 'Updated Transfer Request Status', 'transfer', $id, 'success', "Transfer #{$id} marked as {$status}");

        $studentTarget = $transfer['username'] ?? '';
        if ($studentTarget !== '') {
            $title = ($status === 'approved') ? 'Transfer Request Approved' : 'Transfer Request Rejected';
            $msg = "Your transfer request to {$transfer['requested_company']} was {$status}." . ($remarks ? " Remarks: {$remarks}" : "");
            createNotification(
                $pdo,
                $studentTarget,
                'student',
                'transfer_reviewed',
                $title,
                $msg,
                $id
            );
        }

        if ($status === 'approved') {
            logActivity($pdo, $sessionUser['username'], 'admin', 'transfer_approved', 'Host transfer approved', "Approved company transfer for {$transfer['student_name']} to {$transfer['requested_company']}", $id);
        }

        jsonSuccess(['updated' => true, 'id' => $id, 'status' => ucfirst($status)]);
    }

    if ($method === 'DELETE') {
        $sessionUser = requireAuth(['admin']);
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Invalid Transfer ID.');
        }

        $stmt = $pdo->prepare('DELETE FROM company_transfers WHERE id = ?');
        $stmt->execute([$id]);

        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
