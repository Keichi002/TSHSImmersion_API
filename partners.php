<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

const VALID_MOA_STATUSES = ['active', 'expired', 'pending'];

function normalizeMoaStatus(string $rawStatus, string $fallback = 'active'): string
{
    $normFallback = in_array(strtolower(trim($fallback)), VALID_MOA_STATUSES, true)
        ? strtolower(trim($fallback))
        : 'active';

    $s = strtolower(trim(preg_replace('/\s+/', ' ', $rawStatus) ?? ''));
    if ($s === '') {
        return $normFallback;
    }
    if (in_array($s, VALID_MOA_STATUSES, true)) {
        return $s;
    }
    if (str_contains($s, 'expir') || str_contains($s, 'inactive') || str_contains($s, 'terminat') || str_contains($s, 'cancel')) {
        return 'expired';
    }
    if (str_contains($s, 'pending') || str_contains($s, 'review') || str_contains($s, 'draft') || str_contains($s, 'renewal')) {
        return 'pending';
    }
    if ($s === 'active' || str_contains($s, 'approv') || str_contains($s, 'valid')) {
        return 'active';
    }
    return $normFallback;
}

try {
    $pdo = getConnection();

    try { $pdo->exec("ALTER TABLE partners ADD COLUMN industry_type VARCHAR(100) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE partners ADD COLUMN company_logo VARCHAR(500) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE partners ADD COLUMN industry_sector VARCHAR(150) NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE partners ADD COLUMN contact_position VARCHAR(150) NULL"); } catch (Throwable $e) {}

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $sessionUser = requireAuth(['admin', 'teacher', 'supervisor', 'student', 'monitor', 'coordinator', 'adviser']);

        $companyForSupervisors = trim($_GET['company'] ?? ($_GET['company_name'] ?? ''));
        if (isset($_GET['supervisors']) || (isset($_GET['action']) && $_GET['action'] === 'supervisors')) {
            $supSql = "SELECT id, full_name, username, email, contact_number, company_assignment, status FROM users WHERE role = 'supervisor'";
            $supParams = [];
            if ($companyForSupervisors !== '') {
                $supSql .= " AND (LOWER(TRIM(company_assignment)) = LOWER(TRIM(?)) OR company_assignment LIKE ?)";
                $supParams[] = $companyForSupervisors;
                $supParams[] = '%' . $companyForSupervisors . '%';
            }
            $supSql .= " ORDER BY full_name ASC";
            $supStmt = $pdo->prepare($supSql);
            $supStmt->execute($supParams);
            $supRows = $supStmt->fetchAll(PDO::FETCH_ASSOC);
            jsonSuccess($supRows);
        }
        if (isset($_GET['id'])) {
            reconcileAcknowledgedPartnerMoas($pdo);
            $stmt = $pdo->prepare('
                SELECT p.*, 
                       COUNT(sp.id) as slots_taken,
                       GREATEST(0, p.slots_available - COUNT(sp.id)) as slots_remaining
                FROM partners p
                LEFT JOIN student_profiles sp ON (LOWER(TRIM(COALESCE(sp.company_assignment, ""))) = LOWER(TRIM(p.company_name)) OR (TRIM(COALESCE(sp.company_assignment, "")) = "" AND sp.partner_id = p.id)) AND sp.status = "active"
                WHERE p.id = ?
                GROUP BY p.id
            ');
            $stmt->execute([(int) $_GET['id']]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Partner not found.', 404);
            }

            $actor = actorFromRequest([]);
            logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, 'Manage Partner - ' . $row['company_name'], 'partner', (int) $row['id']);

            jsonSuccess(mapPartnerRow($row));
        }

        reconcileAcknowledgedPartnerMoas($pdo);
        $includeInactive = isset($_GET['include_inactive']) && ($_GET['include_inactive'] === '1' || $_GET['include_inactive'] === 'true');
        $query = '
            SELECT p.*, 
                   COUNT(sp.id) as slots_taken,
                   GREATEST(0, p.slots_available - COUNT(sp.id)) as slots_remaining
            FROM partners p
            LEFT JOIN student_profiles sp ON (sp.partner_id = p.id OR LOWER(TRIM(sp.company_assignment)) = LOWER(TRIM(p.company_name))) AND sp.status = "active"
        ';
        if (!$includeInactive) {
            $query .= ' WHERE p.is_active = 1';
        }
        $query .= ' GROUP BY p.id ORDER BY p.company_name ASC';
        $stmt = $pdo->query($query);
        $rows = array_map('mapPartnerRow', $stmt->fetchAll());
        jsonSuccess($rows);
    }

    if ($method === 'POST') {
        $sessionUser = requireAuth(['admin']);
        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $companyName = formatFormalTitleCase($input['companyName'] ?? '');
        $industrySector = formatFormalTitleCase($input['industrySector'] ?? '');
        $address = formatFormalTitleCase($input['address'] ?? '');
        $contactPerson = formatFormalTitleCase($input['contactPerson'] ?? '');
        $contactPosition = formatFormalTitleCase($input['contactPosition'] ?? ($input['position'] ?? ''));
        $contactNumber = trim($input['contactNumber'] ?? ($input['phone'] ?? ''));
        $email = trim($input['email'] ?? '');
        $slots = (int) ($input['slotsAvailable'] ?? ($input['slots'] ?? 0));
        $dateSigned = $input['dateSigned'] ?? null;
        $expirationDate = $input['expirationDate'] ?? null;
        $moaStatus = computeAutomaticPartnerMoaStatus($expirationDate ?: null);

        if ($companyName === '' || $address === '') {
            jsonError('Company name and address are required.', 400, ['field' => $companyName === '' ? 'companyName' : 'address']);
        }
        if ($contactPerson !== '' && preg_match('/[0-9]/', $contactPerson)) {
            jsonError('Contact person name cannot contain numbers. Letters only.', 422, ['field' => 'contactPerson']);
        }
        if ($contactNumber !== '' && preg_match('/[a-zA-Z]/', $contactNumber)) {
            jsonError('Contact number cannot contain letters. Numbers only.', 422, ['field' => 'contactNumber']);
        }

        // Strict duplicate-prevention check: Company Name (case-insensitive and trimmed)
        $dupStmt = $pdo->prepare('SELECT id, company_name FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) LIMIT 1');
        $dupStmt->execute([$companyName]);
        $existingPartner = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if ($existingPartner) {
            jsonError("The partner company \"{$existingPartner['company_name']}\" already exists.", 409, ['field' => 'companyName']);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO partners (company_name, industry_sector, address, contact_person, contact_position, contact_number, email, slots_available, moa_status, date_signed, expiration_date, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $companyName,
            $industrySector !== '' ? $industrySector : null,
            $address,
            $contactPerson !== '' ? $contactPerson : null,
            $contactPosition !== '' ? $contactPosition : null,
            $contactNumber !== '' ? $contactNumber : null,
            $email !== '' ? $email : null,
            max(0, $slots),
            $moaStatus,
            $dateSigned ?: null,
            $expirationDate ?: null,
        ]);

        $id = (int) $pdo->lastInsertId();
        logAudit($pdo, $actor['username'], $actor['userId'], 'Create Partner - ' . $companyName, 'partner', $id);

        $stmt = $pdo->prepare('SELECT * FROM partners WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapPartnerRow($stmt->fetch()));
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $sessionUser = requireAuth(['admin']);
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Invalid partner ID.');
        }

        $input = getJsonInput();
        $actor = actorFromRequest($input);

        $stmt = $pdo->prepare('SELECT * FROM partners WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            jsonError('Partner not found.', 404);
        }

        $companyName = formatFormalTitleCase($input['companyName'] ?? $existing['company_name']);
        $industrySector = formatFormalTitleCase($input['industrySector'] ?? ($existing['industry_sector'] ?? ''));
        $address = formatFormalTitleCase($input['address'] ?? $existing['address']);
        $contactPerson = formatFormalTitleCase($input['contactPerson'] ?? ($existing['contact_person'] ?? ''));
        $contactPosition = formatFormalTitleCase($input['contactPosition'] ?? ($input['position'] ?? ($existing['contact_position'] ?? '')));
        $contactNumber = trim($input['contactNumber'] ?? ($input['phone'] ?? ($existing['contact_number'] ?? '')));
        $email = trim($input['email'] ?? ($existing['email'] ?? ''));
        $slots = (int) ($input['slotsAvailable'] ?? ($input['slots'] ?? $existing['slots_available']));
        $dateSigned = array_key_exists('dateSigned', $input) ? ($input['dateSigned'] ?: null) : $existing['date_signed'];
        $expirationDate = array_key_exists('expirationDate', $input) ? ($input['expirationDate'] ?: null) : $existing['expiration_date'];
        $moaStatus = computeAutomaticPartnerMoaStatus($expirationDate ?: null);
        $isActive = array_key_exists('isActive', $input) ? (int) (bool) $input['isActive'] : (int) $existing['is_active'];

        if ($companyName === '') {
            jsonError('Company name is required.', 400, ['field' => 'companyName']);
        }
        if ($contactPerson !== '' && preg_match('/[0-9]/', $contactPerson)) {
            jsonError('Contact person name cannot contain numbers. Letters only.', 422, ['field' => 'contactPerson']);
        }
        if ($contactNumber !== '' && preg_match('/[a-zA-Z]/', $contactNumber)) {
            jsonError('Contact number cannot contain letters. Numbers only.', 422, ['field' => 'contactNumber']);
        }

        // Strict duplicate-prevention check: Company Name (case-insensitive, trimmed, excluding this partner)
        $dupStmt = $pdo->prepare('SELECT id, company_name FROM partners WHERE LOWER(TRIM(company_name)) = LOWER(TRIM(?)) AND id != ? LIMIT 1');
        $dupStmt->execute([$companyName, $id]);
        $existingPartner = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if ($existingPartner) {
            jsonError("The partner company \"{$existingPartner['company_name']}\" already exists.", 409, ['field' => 'companyName']);
        }

        $update = $pdo->prepare(
            'UPDATE partners SET company_name = ?, industry_sector = ?, address = ?, contact_person = ?, contact_position = ?, contact_number = ?, email = ?,
             slots_available = ?, moa_status = ?, date_signed = ?, expiration_date = ?, is_active = ? WHERE id = ?'
        );
        $update->execute([
            $companyName,
            $industrySector !== '' ? $industrySector : null,
            $address,
            $contactPerson !== '' ? $contactPerson : null,
            $contactPosition !== '' ? $contactPosition : null,
            $contactNumber !== '' ? $contactNumber : null,
            $email !== '' ? $email : null,
            max(0, $slots),
            $moaStatus,
            $dateSigned ?: null,
            $expirationDate ?: null,
            $isActive,
            $id,
        ]);

        $actionLabel = $isActive ? 'Edit Partner - ' : 'Deactivate Partner - ';
        logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, $actionLabel . $companyName, 'partner', $id);

        $stmt = $pdo->prepare('SELECT * FROM partners WHERE id = ?');
        $stmt->execute([$id]);
        jsonSuccess(mapPartnerRow($stmt->fetch()));
    }

    if ($method === 'DELETE') {
        $sessionUser = requireAuth(['admin']);
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0) {
            jsonError('Invalid partner ID.');
        }

        $input = getJsonInput();
        $actor = actorFromRequest(array_merge($input, $_GET));

        $stmt = $pdo->prepare('SELECT * FROM partners WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            jsonError('Partner company not found.', 404);
        }

        $companyName = trim((string)($existing['company_name'] ?? ''));

        // Clean up all MOA submissions (and uploaded files), MOA signatories, and partner_supervisors for this deleted partner
        try {
            $moaFilesStmt = $pdo->prepare('SELECT file_path FROM moa_submissions WHERE partner_id = ? OR (? != "" AND LOWER(TRIM(company_name)) = LOWER(TRIM(?)))');
            $moaFilesStmt->execute([$id, $companyName, $companyName]);
            foreach ($moaFilesStmt->fetchAll(PDO::FETCH_COLUMN) as $fp) {
                $bn = basename((string)$fp);
                if ($bn !== '') {
                    $diskPath = __DIR__ . '/uploads/moas/' . $bn;
                    if (is_file($diskPath)) {
                        @unlink($diskPath);
                    }
                }
            }
            $pdo->prepare('DELETE FROM moa_submissions WHERE partner_id = ? OR (? != "" AND LOWER(TRIM(company_name)) = LOWER(TRIM(?)))')
                ->execute([$id, $companyName, $companyName]);
        } catch (Throwable $e) {}
        try {
            $pdo->prepare('DELETE FROM moa_signatories WHERE partner_id = ?')->execute([$id]);
        } catch (Throwable $e) {}
        try {
            $pdo->prepare('DELETE FROM partner_supervisors WHERE partner_id = ?')->execute([$id]);
        } catch (Throwable $e) {}

        try {
            $delete = $pdo->prepare('DELETE FROM partners WHERE id = ?');
            $delete->execute([$id]);
        } catch (PDOException $e) {
            $soft = $pdo->prepare('UPDATE partners SET is_active = 0 WHERE id = ?');
            $soft->execute([$id]);
        }
        logAudit($pdo, $sessionUser['username'], $sessionUser['id'] ?? null, 'Delete Partner - ' . $existing['company_name'], 'partner', $id);

        jsonSuccess(['deleted' => true]);
    }

    jsonError('Method not allowed.', 405);
} catch (PDOException $e) {
    if (str_contains($e->getMessage(), 'Unknown database') || str_contains($e->getMessage(), "doesn't exist")) {
        jsonError('Database not set up. Open api/setup.php in your browser first.', 503);
    }
    handleDatabaseException($e, 'Partner operation failed');
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}
