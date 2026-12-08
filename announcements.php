<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function ensureAnnouncementImageColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'image_data'");
        if (!$colStmt || !$colStmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE announcements ADD COLUMN image_data MEDIUMTEXT NULL AFTER message");
        }
        $audStmt = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'audience'");
        $audCol = $audStmt ? $audStmt->fetch(PDO::FETCH_ASSOC) : null;
        if ($audCol && stripos((string)($audCol['Type'] ?? ''), 'enum') !== false) {
            $pdo->exec("ALTER TABLE announcements MODIFY COLUMN audience VARCHAR(100) NOT NULL DEFAULT 'all'");
        }
    } catch (Throwable $e) {}
}

function sanitizeAnnouncementImageData($raw): ?string
{
    if ($raw === null || $raw === '') return null;
    if (!is_string($raw)) {
        jsonError('Invalid announcement image payload.', 422);
    }
    $trimmed = trim($raw);
    if ($trimmed === '') return null;
    if (!preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $trimmed)) {
        jsonError('Announcement image must be a valid PNG, JPG, GIF, or WebP image.', 422);
    }
    if (strlen($trimmed) > 5 * 1024 * 1024) {
        jsonError('Announcement image is too large (max ~3.5 MB). Please choose a smaller image.', 422);
    }
    return $trimmed;
}

function getTeacherAnnouncementAuthorRoles(): array
{
    return [
        'teacher',
        'teacher_adviser',
        'teacher adviser',
        'teacher_monitor',
        'teacher monitor',
        'adviser',
        'monitor',
        'coordinator',
    ];
}

function isTeacherAnnouncementAuthorRole(?string $role): bool
{
    $norm = strtolower(trim((string) ($role ?? '')));
    return $norm !== '' && in_array($norm, getTeacherAnnouncementAuthorRoles(), true);
}

try {
    $pdo = getConnection();
    ensureAnnouncementImageColumn($pdo);

    $method = $_SERVER['REQUEST_METHOD'];
    $sessionUser = getCurrentUserSession();

    
    
    if ($method === 'GET') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : null;
        $role = strtolower(trim($_GET['role'] ?? ($sessionUser['role'] ?? '')));
        $username = trim($_GET['username'] ?? ($sessionUser['username'] ?? ''));
        $audience = trim($_GET['audience'] ?? '');
        $isInbox = isset($_GET['my_inbox']) && ($_GET['my_inbox'] === '1' || $_GET['my_inbox'] === 'true');
        $isSentByMe = isset($_GET['sent_by_me']) && ($_GET['sent_by_me'] === '1' || $_GET['sent_by_me'] === 'true');
        $authorUser = trim($_GET['author'] ?? ($_GET['author_username'] ?? ''));

        if ($id) {
            $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                jsonError('Announcement not found.', 404);
            }

            $statStmt = $pdo->prepare('
                SELECT 
                    COUNT(*) as total_recipients,
                    SUM(CASE WHEN is_read = 1 THEN 1 ELSE 0 END) as read_count,
                    SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) as unread_count
                FROM announcement_recipients
                WHERE announcement_id = ?
            ');
            $statStmt->execute([$id]);
            $stats = $statStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_recipients' => 0, 'read_count' => 0, 'unread_count' => 0];

            $isReadByUser = false;
            $readAt = null;
            if ($username !== '') {
                $userRecStmt = $pdo->prepare('SELECT is_read, read_at FROM announcement_recipients WHERE announcement_id = ? AND username = ? LIMIT 1');
                $userRecStmt->execute([$id, $username]);
                $userRec = $userRecStmt->fetch(PDO::FETCH_ASSOC);
                if ($userRec) {
                    $isReadByUser = (bool)$userRec['is_read'];
                    $readAt = $userRec['read_at'];
                }
            }

            jsonSuccess([
                'id'              => (int)$row['id'],
                'title'           => $row['title'],
                'audience'        => $row['audience'],
                'targetType'      => $row['target_type'] ?? 'all',
                'targetValue'     => $row['target_value'] ?? null,
                'priority'        => $row['priority'],
                'message'         => $row['message'],
                'imageData'       => $row['image_data'] ?? null,
                'status'          => $row['status'],
                'authorId'        => isset($row['author_id']) ? (int)$row['author_id'] : null,
                'authorRole'      => $row['author_role'] ?? 'admin',
                'authorName'      => $row['author_name'] ?? ($row['created_by'] ?? 'Coordinator'),
                'createdBy'       => $row['created_by'] ?? ($row['author_name'] ?? 'Coordinator'),
                'createdAt'       => $row['created_at'],
                'updatedAt'       => $row['updated_at'],
                'totalRecipients' => (int)($stats['total_recipients'] ?? 0),
                'readCount'       => (int)($stats['read_count'] ?? 0),
                'unreadCount'     => (int)($stats['unread_count'] ?? 0),
                'isRead'          => $isReadByUser,
                'readAt'          => $readAt
            ]);
        }

        if ($isSentByMe || $authorUser !== '') {
            $queryAuthor = $authorUser ?: $username;
            $lookupId = 0;
            $lookupName = $queryAuthor;
            $lookupUser = $queryAuthor;

            if ($queryAuthor !== '') {
                $uStmt = $pdo->prepare("SELECT id, username, full_name FROM users WHERE username = ? OR full_name = ? LIMIT 1");
                $uStmt->execute([$queryAuthor, $queryAuthor]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($uRow) {
                    $lookupId = (int)$uRow['id'];
                    $lookupName = $uRow['full_name'] ?: $queryAuthor;
                    $lookupUser = $uRow['username'] ?: $queryAuthor;
                }
            }
            if ($lookupId === 0 && isset($sessionUser['id'])) {
                $lookupId = (int)$sessionUser['id'];
            }

            $stmt = $pdo->prepare("
                SELECT a.*,
                       COUNT(ar.id) as total_recipients,
                       SUM(CASE WHEN ar.is_read = 1 THEN 1 ELSE 0 END) as read_count,
                       SUM(CASE WHEN ar.is_read = 0 THEN 1 ELSE 0 END) as unread_count
                FROM announcements a
                LEFT JOIN announcement_recipients ar ON ar.announcement_id = a.id
                WHERE a.created_by = ? 
                   OR a.author_name = ? 
                   OR a.created_by = ? 
                   OR a.author_name = ?
                   OR (a.author_id IS NOT NULL AND a.author_id = ?)
                GROUP BY a.id
                ORDER BY a.created_at DESC
            ");
            $stmt->execute([$lookupUser, $lookupUser, $lookupName, $lookupName, $lookupId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $data = array_map(function($r) {
                return [
                    'id'              => (int)$r['id'],
                    'title'           => $r['title'],
                    'audience'        => $r['audience'],
                    'targetType'      => $r['target_type'] ?? 'all',
                    'targetValue'     => $r['target_value'] ?? null,
                    'priority'        => $r['priority'],
                    'message'         => $r['message'],
                    'imageData'       => $r['image_data'] ?? null,
                    'status'          => $r['status'],
                    'authorRole'      => $r['author_role'] ?? 'teacher',
                    'authorName'      => $r['author_name'] ?? ($r['created_by'] ?? 'Teacher'),
                    'createdBy'       => $r['created_by'],
                    'createdAt'       => $r['created_at'],
                    'updatedAt'       => $r['updated_at'],
                    'totalRecipients' => (int)($r['total_recipients'] ?? 0),
                    'readCount'       => (int)($r['read_count'] ?? 0),
                    'unreadCount'     => (int)($r['unread_count'] ?? 0)
                ];
            }, $rows);

            jsonSuccess($data);
        }

        if ($isInbox || $username !== '') {
            if ($username !== '' && ($role === 'student' || $role === '')) {
                try {
                    syncAnnouncementsForStudent($pdo, ['username' => $username]);
                } catch (Throwable $e) {}
            }

            $teacherRoleSqlList = "'teacher', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'adviser', 'monitor', 'coordinator'";
            $adminExcludeSql = $role === 'admin'
                ? " AND LOWER(TRIM(COALESCE(a.author_role, 'admin'))) NOT IN ({$teacherRoleSqlList}) "
                : '';

            $stmt = $pdo->prepare("
                SELECT DISTINCT a.*, 
                       COALESCE(ar.is_read, 0) as is_read,
                       ar.read_at,
                       ar.id as recipient_record_id
                FROM announcements a
                LEFT JOIN announcement_recipients ar ON (ar.announcement_id = a.id AND LOWER(TRIM(ar.username)) = LOWER(?))
                WHERE LOWER(a.status) = 'published'
                  {$adminExcludeSql}
                  AND (
                      LOWER(TRIM(ar.username)) = LOWER(?)
                      OR (
                          LOWER(TRIM(COALESCE(a.author_role, 'admin'))) NOT IN ({$teacherRoleSqlList})
                          AND (
                              LOWER(a.audience) IN ('everyone', 'all')
                              OR LOWER(a.audience) LIKE ?
                              OR (LOWER(COALESCE(a.target_type, '')) = 'role' AND LOWER(COALESCE(a.target_value, '')) = ?)
                              OR LOWER(COALESCE(a.target_value, '')) IN ('everyone', 'all', 'all users', 'all portal users')
                              OR LOWER(COALESCE(a.target_value, '')) LIKE ?
                          )
                      )
                  )
                ORDER BY a.created_at DESC
            ");
            $roleParam = '%' . ($role ?: 'student') . '%';
            $stmt->execute([$username, $username, $roleParam, $role ?: 'student', $roleParam]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $data = array_map(function($r) {
                return [
                    'id'          => (int)$r['id'],
                    'title'       => $r['title'],
                    'audience'    => $r['audience'] ?: ($r['target_value'] ?? 'Everyone'),
                    'targetType'  => $r['target_type'] ?? 'all',
                    'targetValue' => $r['target_value'] ?? null,
                    'priority'    => $r['priority'],
                    'message'     => $r['message'],
                    'imageData'   => $r['image_data'] ?? null,
                    'status'      => $r['status'],
                    'authorRole'  => $r['author_role'] ?? 'admin',
                    'authorName'  => $r['author_name'] ?? ($r['created_by'] ?? 'System Coordinator'),
                    'createdBy'   => $r['created_by'],
                    'createdAt'   => $r['created_at'],
                    'updatedAt'   => $r['updated_at'],
                    'isRead'      => (bool)$r['is_read'],
                    'readAt'      => $r['read_at']
                ];
            }, $rows);

            jsonSuccess($data);
        }

        $query = 'SELECT a.*, 
                         COUNT(ar.id) as total_recipients,
                         SUM(CASE WHEN ar.is_read = 1 THEN 1 ELSE 0 END) as read_count
                  FROM announcements a
                  LEFT JOIN announcement_recipients ar ON ar.announcement_id = a.id';
        $params = [];
        $conditions = [];

        if ($role !== '' && strtolower($role) !== 'admin') {
            $normRole = strtolower($role);
            $conditions[] = "(a.audience = 'Everyone' OR a.audience = 'all' OR LOWER(a.audience) LIKE ?)";
            $params[] = '%' . $normRole . '%';
            $conditions[] = "a.status = 'Published'";
        } else {
            if ($role === 'admin') {
                $conditions[] = "LOWER(TRIM(COALESCE(a.author_role, 'admin'))) NOT IN ('teacher', 'teacher_adviser', 'teacher adviser', 'teacher_monitor', 'teacher monitor', 'adviser', 'monitor', 'coordinator')";
            }
            if ($audience !== '') {
                $conditions[] = 'a.audience = ?';
                $params[] = $audience;
            }
        }

        if (!empty($conditions)) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $query .= ' GROUP BY a.id ORDER BY a.created_at DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = array_map(function($r) {
            return [
                'id'              => (int)$r['id'],
                'title'           => $r['title'],
                'audience'        => $r['audience'],
                'targetType'      => $r['target_type'] ?? 'all',
                'targetValue'     => $r['target_value'] ?? null,
                'priority'        => $r['priority'],
                'message'         => $r['message'],
                'imageData'       => $r['image_data'] ?? null,
                'status'          => $r['status'],
                'authorRole'      => $r['author_role'] ?? 'admin',
                'authorName'      => $r['author_name'] ?? ($r['created_by'] ?? 'Coordinator'),
                'createdBy'       => $r['created_by'],
                'createdAt'       => $r['created_at'],
                'updatedAt'       => $r['updated_at'],
                'totalRecipients' => (int)($r['total_recipients'] ?? 0),
                'readCount'       => (int)($r['read_count'] ?? 0)
            ];
        }, $rows);

        jsonSuccess($data);
    }

    
    
    if ($method === 'POST') {
        $actor = requireAuth(['admin', 'teacher']);
        $input = getJsonInput();

        $title = trim($input['title'] ?? '');
        $message = trim($input['message'] ?? '');
        $imageData = sanitizeAnnouncementImageData($input['imageData'] ?? ($input['image_data'] ?? null));
        $priority = trim($input['priority'] ?? 'General Notice');
        $status = trim($input['status'] ?? 'Published');
        $targetType = trim($input['targetType'] ?? ($input['target_type'] ?? 'all'));
        $targetValue = trim($input['targetValue'] ?? ($input['target_value'] ?? ($input['audience'] ?? 'Everyone')));
        $audience = trim($input['audience'] ?? ($targetValue ?: 'Everyone'));
        $specificUsernames = $input['recipients'] ?? ($input['studentUsernames'] ?? ($input['usernames'] ?? []));

        if ($title === '') {
            jsonError('Announcement title is required.', 422);
        }
        if ($message === '') {
            jsonError('Announcement message content is required.', 422);
        }

        $authorId = $actor['userId'] ?? ($sessionUser['id'] ?? null);
        $authorRole = $actor['role'] ?: ($sessionUser['role'] ?? 'admin');
        $authorSubRole = $input['subRole'] ?? ($sessionUser['sub_role'] ?? '');
        $authorName = $input['authorName'] ?? ($input['fullName'] ?? ($sessionUser['fullName'] ?? ($sessionUser['full_name'] ?? ($actor['username'] ?: 'Work Immersion Coordinator'))));

        if (!empty($actor['username'])) {
            $uStmt = $pdo->prepare("SELECT id, full_name, role, sub_role FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1");
            $uStmt->execute([$actor['username']]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if (!$authorId) {
                    $authorId = (int)$uRow['id'];
                }
                if (empty($authorRole) || strtolower(trim((string)$authorRole)) === 'admin') {
                    // Preserve canonical role from users row unless already explicit
                    if (!empty($uRow['role']) && isTeacherAnnouncementAuthorRole($uRow['role'])) {
                        $authorRole = $uRow['role'];
                    }
                }
                if ($authorSubRole === '' && !empty($uRow['sub_role'])) {
                    $authorSubRole = $uRow['sub_role'];
                }
                if (empty($authorName) || $authorName === $actor['username']) {
                    $authorName = $uRow['full_name'] ?: $actor['username'];
                }
            }
        }
        $createdBy = $authorName;

        $isTeacherAuthor = isTeacherAnnouncementAuthorRole($authorRole) || isTeacherAnnouncementAuthorRole($authorSubRole);
        if ($isTeacherAuthor && strtolower(trim((string)$authorRole)) === '') {
            $authorRole = 'teacher';
        }
        if ($isTeacherAuthor) {
            $normAudience = strtolower($audience);
            $normTarget = strtolower($targetValue);
            $normType = strtolower($targetType);
            $disallowedTargets = ['supervisor', 'supervisors', 'industry supervisors', 'everyone', 'everyone in portal', 'all', 'teacher', 'teachers', 'admin', 'admins'];
            if (
                $normType === 'role'
                || in_array($normAudience, $disallowedTargets, true)
                || in_array($normTarget, $disallowedTargets, true)
            ) {
                jsonError('Teachers can only publish announcements to students.', 403);
            }
            if ($normType === 'all' || $normType === '') {
                $targetType = 'designated';
            }
            if ($audience === '' || strtolower($audience) === 'everyone') {
                $audience = 'All Designated Students';
            }
        }

        $stmt = $pdo->prepare('
            INSERT INTO announcements 
            (title, audience, target_type, target_value, priority, message, image_data, status, author_id, author_role, author_name, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $title, $audience, $targetType, $targetValue, $priority, $message, $imageData, $status,
            $authorId, $authorRole, $authorName, $createdBy
        ]);
        $announcementId = (int)$pdo->lastInsertId();

        $recipients = []; 

        if ($isTeacherAuthor) {
            $teacherId = $authorId;
            $teacherUser = $actor['username'];
            $teacherName = $authorName;

            // Fetch teacher's assigned section from users table
            $teacherSection = '';
            if (!empty($teacherUser) || $teacherId > 0) {
                $uSecStmt = $pdo->prepare("SELECT section_assignment FROM users WHERE id = ? OR username = ? LIMIT 1");
                $uSecStmt->execute([$teacherId, $teacherUser]);
                $uSecRow = $uSecStmt->fetch(PDO::FETCH_ASSOC);
                if ($uSecRow) {
                    $teacherSection = trim($uSecRow['section_assignment'] ?? '');
                }
            }

            // A teacher can ONLY announce to students they manage or students in their assigned class section
            $teacherScopeSql = '
                (
                    (sp.teacher_id = ? AND sp.teacher_id > 0)
                    OR (sp.teacher_username = ? AND sp.teacher_username != "")
                    OR (? != "" AND (sp.teacher_name LIKE ? OR sp.teacher_name = ?))
                    ' . (!empty($teacherSection) ? 'OR sp.section = ?' : '') . '
                )
            ';
            $teacherScopeParams = [
                $teacherId,
                $teacherUser,
                $teacherName,
                "%{$teacherName}%",
                $teacherName
            ];
            if (!empty($teacherSection)) {
                $teacherScopeParams[] = $teacherSection;
            }

            if (!empty($specificUsernames) && is_array($specificUsernames)) {
                $inP = implode(',', array_fill(0, count($specificUsernames), '?'));
                $tQuery = $pdo->prepare("
                    SELECT u.id, u.username, u.role 
                    FROM users u
                    INNER JOIN student_profiles sp ON (sp.user_id = u.id OR sp.email = u.email OR sp.full_name = u.full_name)
                    WHERE u.role = 'student'
                      AND {$teacherScopeSql}
                      AND (u.username IN ({$inP}) OR sp.lrn IN ({$inP}))
                ");
                $params = array_merge($teacherScopeParams, $specificUsernames, $specificUsernames);
                $tQuery->execute($params);
                $recipients = $tQuery->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($targetType === 'section' && !empty($targetValue)) {
                $tQuery = $pdo->prepare("
                    SELECT u.id, u.username, u.role 
                    FROM users u
                    INNER JOIN student_profiles sp ON (sp.user_id = u.id OR sp.email = u.email OR sp.full_name = u.full_name)
                    WHERE u.role = 'student'
                      AND {$teacherScopeSql}
                      AND sp.section = ?
                ");
                $params = array_merge($teacherScopeParams, [$targetValue]);
                $tQuery->execute($params);
                $recipients = $tQuery->fetchAll(PDO::FETCH_ASSOC);

                if (empty($recipients)) {
                    jsonError("You cannot announce to section '{$targetValue}'. Teachers can only announce to the class section and students they manage.", 403);
                }
            } elseif ($targetType === 'strand' && !empty($targetValue)) {
                $tQuery = $pdo->prepare("
                    SELECT u.id, u.username, u.role 
                    FROM users u
                    INNER JOIN student_profiles sp ON (sp.user_id = u.id OR sp.email = u.email OR sp.full_name = u.full_name)
                    WHERE u.role = 'student'
                      AND {$teacherScopeSql}
                      AND (sp.strand = ? OR sp.track = ? OR sp.strand LIKE ? OR sp.track LIKE ?)
                ");
                $params = array_merge($teacherScopeParams, [$targetValue, $targetValue, "%{$targetValue}%", "%{$targetValue}%"]);
                $tQuery->execute($params);
                $recipients = $tQuery->fetchAll(PDO::FETCH_ASSOC);

                if (empty($recipients)) {
                    jsonError("You cannot announce to strand '{$targetValue}'. Teachers can only announce to the class strand and students they manage.", 403);
                }
            } else {
                $tQuery = $pdo->prepare("
                    SELECT u.id, u.username, u.role 
                    FROM users u
                    INNER JOIN student_profiles sp ON (sp.user_id = u.id OR sp.email = u.email OR sp.full_name = u.full_name)
                    WHERE u.role = 'student'
                      AND {$teacherScopeSql}
                ");
                $tQuery->execute($teacherScopeParams);
                $recipients = $tQuery->fetchAll(PDO::FETCH_ASSOC);

                // DO NOT fall back to school-wide students! A teacher must only reach students they manage.
            }
        } else {
            
            if (!empty($specificUsernames) && is_array($specificUsernames)) {
                $inP = implode(',', array_fill(0, count($specificUsernames), '?'));
                $aQuery = $pdo->prepare("SELECT id, username, role FROM users WHERE username IN ({$inP}) AND status = 'active'");
                $aQuery->execute($specificUsernames);
                $recipients = $aQuery->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($audience === 'Students' || strtolower($audience) === 'students' || $targetValue === 'students') {
                $aQuery = $pdo->query("SELECT id, username, role FROM users WHERE role = 'student' AND status = 'active'");
                $recipients = $aQuery->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($audience === 'Teachers' || strtolower($audience) === 'teachers' || $targetValue === 'teachers') {
                $aQuery = $pdo->query("SELECT id, username, role FROM users WHERE role = 'teacher' AND status = 'active'");
                $recipients = $aQuery->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($audience === 'Supervisors' || strtolower($audience) === 'supervisors' || $targetValue === 'supervisors') {
                $aQuery = $pdo->query("SELECT id, username, role FROM users WHERE role = 'supervisor' AND status = 'active'");
                $recipients = $aQuery->fetchAll(PDO::FETCH_ASSOC);
            } else {
                
                $aQuery = $pdo->query("SELECT id, username, role FROM users WHERE status = 'active'");
                $recipients = $aQuery->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        $insRec = $pdo->prepare("
            INSERT INTO announcement_recipients (announcement_id, user_id, username, role, is_read)
            VALUES (?, ?, ?, ?, 0)
            ON DUPLICATE KEY UPDATE is_read = 0
        ");

        $deliveredCount = 0;
        foreach ($recipients as $rec) {
            $rUsername = $rec['username'] ?? '';
            $rRole = $rec['role'] ?? 'student';
            $rId = isset($rec['id']) ? (int)$rec['id'] : null;

            if ($rUsername === '' || $rUsername === $actor['username']) {
                continue;
            }
            if ($isTeacherAuthor && strtolower(trim((string) $rRole)) !== 'student') {
                continue;
            }

            $insRec->execute([$announcementId, $rId, $rUsername, $rRole]);

            createNotification(
                $pdo,
                $rUsername,
                $rRole,
                'announcement',
                "New Announcement: {$title}",
                "From {$authorName}: " . mb_strimwidth($message, 0, 100, '...'),
                $announcementId
            );

            $deliveredCount++;
        }

        logAudit(
            $pdo,
            $actor['username'],
            $authorId,
            'Created announcement',
            'announcement',
            $announcementId,
            'success',
            "Title: {$title} | Target: {$audience} | Delivered to: {$deliveredCount} user(s)"
        );

        jsonSuccess([
            'id'             => $announcementId,
            'title'          => $title,
            'audience'       => $audience,
            'targetType'     => $targetType,
            'targetValue'    => $targetValue,
            'priority'       => $priority,
            'message'        => $message,
            'imageData'      => $imageData,
            'status'         => $status,
            'authorRole'     => $authorRole,
            'authorName'     => $authorName,
            'createdBy'      => $createdBy,
            'deliveredCount' => $deliveredCount,
            'createdAt'      => date('Y-m-d H:i:s'),
            'updatedAt'      => date('Y-m-d H:i:s')
        ]);
    }

    
    
    if ($method === 'PUT' || $method === 'PATCH') {
        $input = getJsonInput();
        $actor = actorFromRequest($input);
        $action = trim($input['action'] ?? ($_GET['action'] ?? 'update'));

        if ($action === 'mark_read') {
            $annId = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);
            $username = trim($input['username'] ?? ($sessionUser['username'] ?? ($actor['username'] ?? '')));

            if ($annId <= 0 || $username === '') {
                jsonError('Announcement ID and username are required to mark as read.', 422);
            }

            $upd = $pdo->prepare("
                UPDATE announcement_recipients 
                SET is_read = 1, read_at = CURRENT_TIMESTAMP 
                WHERE announcement_id = ? AND username = ?
            ");
            $upd->execute([$annId, $username]);

            if ($upd->rowCount() === 0) {
                
                $uStmt = $pdo->prepare("SELECT id, role FROM users WHERE username = ? LIMIT 1");
                $uStmt->execute([$username]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                $uId = $uRow ? (int)$uRow['id'] : null;
                $uRole = $uRow ? $uRow['role'] : 'student';

                $ins = $pdo->prepare("
                    INSERT INTO announcement_recipients (announcement_id, user_id, username, role, is_read, read_at)
                    VALUES (?, ?, ?, ?, 1, CURRENT_TIMESTAMP)
                    ON DUPLICATE KEY UPDATE is_read = 1, read_at = CURRENT_TIMESTAMP
                ");
                $ins->execute([$annId, $uId, $username, $uRole]);
            }

            try {
                $notifUpd = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE username = ? AND related_id = ? AND type = 'announcement'");
                $notifUpd->execute([$username, (string)$annId]);
            } catch (Throwable $e) {}

            jsonSuccess(['markedRead' => true, 'announcementId' => $annId, 'username' => $username]);
        }

        $sessionUser = requireAuth(['admin', 'teacher']);
        $actor = $sessionUser;

        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);
        if (!$id) {
            jsonError('Announcement ID is required for update.', 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            jsonError('Announcement not found.', 404);
        }

        $title = trim($input['title'] ?? $existing['title']);
        $audience = trim($input['audience'] ?? $existing['audience']);
        $priority = trim($input['priority'] ?? $existing['priority']);
        $message = trim($input['message'] ?? $existing['message']);
        $hasImageKey = array_key_exists('imageData', $input) || array_key_exists('image_data', $input);
        $imageData = $hasImageKey
            ? sanitizeAnnouncementImageData($input['imageData'] ?? ($input['image_data'] ?? null))
            : ($existing['image_data'] ?? null);
        $status = trim($input['status'] ?? $existing['status']);
        $now = date('Y-m-d H:i:s');

        $updateStmt = $pdo->prepare('
            UPDATE announcements
            SET title = ?, audience = ?, priority = ?, message = ?, image_data = ?, status = ?, updated_at = ?
            WHERE id = ?
        ');
        $updateStmt->execute([$title, $audience, $priority, $message, $imageData, $status, $now, $id]);

        logAudit(
            $pdo,
            $actor['username'],
            $actor['userId'],
            'Updated announcement',
            'announcement',
            $id,
            'success',
            "Title: {$title} | Audience: {$audience}"
        );

        jsonSuccess([
            'id'        => $id,
            'title'     => $title,
            'audience'  => $audience,
            'priority'  => $priority,
            'message'   => $message,
            'imageData' => $imageData,
            'status'    => $status,
            'createdBy' => $existing['created_by'],
            'createdAt' => $existing['created_at'],
            'updatedAt' => $now
        ]);
    }

    
    
    if ($method === 'DELETE') {
        $actor = requireAuth(['admin', 'teacher']);
        $input = getJsonInput();
        $id = isset($input['id']) ? (int)$input['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);

        if (!$id && (!empty($input['title']) || !empty($_GET['title']))) {
            $t = trim($input['title'] ?? $_GET['title'] ?? '');
            $find = $pdo->prepare('SELECT id FROM announcements WHERE title = ? LIMIT 1');
            $find->execute([$t]);
            $fId = $find->fetchColumn();
            if ($fId) $id = (int)$fId;
        }

        if (!$id) {
            jsonError('Announcement ID is required for deletion.', 400);
        }

        $stmt = $pdo->prepare('SELECT title FROM announcements WHERE id = ?');
        $stmt->execute([$id]);
        $ann = $stmt->fetch(PDO::FETCH_ASSOC);

        try {
            $pdo->prepare('DELETE FROM announcement_recipients WHERE announcement_id = ?')->execute([$id]);
        } catch (Throwable $e) {}

        $delStmt = $pdo->prepare('DELETE FROM announcements WHERE id = ?');
        $delStmt->execute([$id]);

        logAudit(
            $pdo,
            $actor['username'],
            $actor['userId'],
            'Deleted announcement',
            'announcement',
            $id,
            'success',
            "Title: " . ($ann['title'] ?? 'ID ' . $id)
        );

        jsonSuccess(['deleted' => true, 'id' => $id]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    jsonError($e->getMessage(), 500);
}

