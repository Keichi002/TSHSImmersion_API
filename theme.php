<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/helpers.php';

setCorsHeaders('GET, POST, PUT, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

startSessionIfNeeded();

function normalizeThemeConfigPayload(array $raw): array
{
    $normHex = function ($val, string $fallback): string {
        $s = strtoupper(trim((string) $val));
        if (preg_match('/^#[0-9A-F]{6}$/', $s)) {
            return $s;
        }
        return $fallback;
    };

    $rawCustom = is_array($raw['custom'] ?? null) ? $raw['custom'] : [];
    $customBase = (strtolower((string) ($rawCustom['base'] ?? 'dark')) === 'light') ? 'light' : 'dark';
    $intensity = (int) ($rawCustom['intensity'] ?? 75);
    $intensity = max(15, min(100, $intensity));

    $custom = [
        'base'        => $customBase,
        'primary'     => $normHex($rawCustom['primary'] ?? '', '#5865F2'),
        'secondary'   => $normHex($rawCustom['secondary'] ?? '', '#EB459E'),
        'useGradient' => ($rawCustom['useGradient'] ?? true) !== false,
        'intensity'   => $intensity,
    ];

    $presetRaw = strtolower(trim((string) ($raw['preset'] ?? 'default')));
    if ($presetRaw === '' || !preg_match('/^[a-z0-9_-]{1,64}$/', $presetRaw)) {
        $presetRaw = 'default';
    }

    $baseRaw = strtolower(trim((string) ($raw['base'] ?? ($presetRaw === 'custom' ? $customBase : 'light'))));
    $base = ($baseRaw === 'dark') ? 'dark' : 'light';

    return [
        'base'   => $base,
        'preset' => $presetRaw,
        'custom' => $custom,
    ];
}

try {
    $pdo = getConnection();
    $authUser = requireAuth(['student', 'teacher', 'adviser', 'monitor', 'supervisor', 'coordinator', 'admin']);
    $userId = (int) ($authUser['id'] ?? 0);
    $username = trim((string) ($authUser['username'] ?? ''));

    if ($userId <= 0 && $username === '') {
        jsonError('Not authenticated.', 401);
    }

    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        if ($userId > 0) {
            $stmt = $pdo->prepare('SELECT theme_config FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
        } else {
            $stmt = $pdo->prepare('SELECT theme_config FROM users WHERE LOWER(TRIM(username)) = LOWER(TRIM(?)) LIMIT 1');
            $stmt->execute([$username]);
        }
        $rawJson = $stmt->fetchColumn();
        $decoded = (!empty($rawJson) && is_string($rawJson)) ? json_decode($rawJson, true) : null;
        $config = is_array($decoded) ? normalizeThemeConfigPayload($decoded) : null;

        jsonSuccess([
            'themeConfig' => $config
        ]);
    }

    if ($method === 'POST' || $method === 'PUT') {
        $input = getJsonInput();
        $themePayload = is_array($input['themeConfig'] ?? null)
            ? $input['themeConfig']
            : (is_array($input['theme'] ?? null) ? $input['theme'] : $input);

        $normalized = normalizeThemeConfigPayload($themePayload);
        $encoded = json_encode($normalized);

        if ($userId > 0) {
            $upd = $pdo->prepare('UPDATE users SET theme_config = ? WHERE id = ?');
            $upd->execute([$encoded, $userId]);
        } else {
            $upd = $pdo->prepare('UPDATE users SET theme_config = ? WHERE LOWER(TRIM(username)) = LOWER(TRIM(?))');
            $upd->execute([$encoded, $username]);
        }

        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $_SESSION['user']['themeConfig'] = $normalized;
        }

        jsonSuccess([
            'themeConfig' => $normalized,
            'saved'       => true
        ]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $e) {
    handleDatabaseException($e instanceof PDOException ? $e : new PDOException($e->getMessage(), (int) $e->getCode()), 'Failed processing theme preference.');
}
