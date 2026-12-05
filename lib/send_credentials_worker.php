<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$jobFile = $argv[1] ?? '';
if ($jobFile === '' || !is_file($jobFile)) {
    exit(0);
}

$tempDir = realpath(sys_get_temp_dir());
$realJobFile = realpath($jobFile);
if ($tempDir === false || $realJobFile === false || !str_starts_with($realJobFile, $tempDir) || !str_starts_with(basename($realJobFile), 'tshs_mail_')) {
    exit(1);
}

$raw = @file_get_contents($realJobFile);
@unlink($realJobFile);
if ($raw === false || $raw === '') {
    exit(0);
}

$jobs = json_decode($raw, true);
if (!is_array($jobs) || empty($jobs)) {
    exit(0);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers.php';

try {
    $pdo = getConnection();
} catch (Throwable $e) {
    $pdo = null;
}

foreach ($jobs as $job) {
    if (!is_array($job)) {
        continue;
    }
    $targetEmail = trim((string)($job['toEmail'] ?? ''));
    $fullName = (string)($job['fullName'] ?? '');
    $username = (string)($job['username'] ?? '');
    $password = (string)($job['password'] ?? '');
    $senderTitle = (string)($job['senderTitle'] ?? 'System Administrator');
    $portalUrl = (string)($job['portalUrl'] ?? '');
    $userId = isset($job['userId']) ? (int)$job['userId'] : null;
    $actorUsername = (string)($job['actorUsername'] ?? 'admin');
    $actorUserId = isset($job['actorUserId']) ? (int)$job['actorUserId'] : null;
    $auditScope = (string)($job['auditScope'] ?? 'Account Credentials');

    if ($targetEmail === '' || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
        continue;
    }

    try {
        $sent = sendStudentCredentialsEmail($targetEmail, $fullName, $username, $password, $senderTitle, $portalUrl);
        if ($pdo) {
            if ($sent) {
                logAudit($pdo, $actorUsername, $actorUserId, "Email Sent - {$auditScope}", 'user', $userId, 'success', "Sent login credentials to {$targetEmail}");
            } else {
                logAudit($pdo, $actorUsername, $actorUserId, "Email Failed - {$auditScope}", 'user', $userId, 'failed', "SMTP mail delivery failed for {$targetEmail}.");
            }
        }
    } catch (Throwable $e) {
        if ($pdo) {
            logAudit($pdo, $actorUsername, $actorUserId, "Email Failed - {$auditScope}", 'user', $userId, 'failed', $e->getMessage());
        }
    }
}
