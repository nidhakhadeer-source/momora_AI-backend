<?php
// =============================================================================
// Momora AI - Admin Profile Endpoint (GET)
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = require_auth(['admin']);
$adminId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. GET required.'
    ]);
}

function buildAdminPhotoUrl($photoPath) {
    if (empty($photoPath)) {
        return null;
    }
    if (preg_match('#^https?://(?:localhost|127\.0\.0\.1)(?::\d+)?(?:/.*)?/(uploads/.+)$#i', $photoPath, $m)) {
        $photoPath = $m[1];
    } elseif (preg_match('/^https?:\/\//i', $photoPath)) {
        return $photoPath;
    }

    $proto = !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');

    $host = !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
        ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0])
        : ($_SERVER['HTTP_HOST'] ?? 'localhost');

    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $scriptDir = dirname($scriptName);
    $appBaseDir = dirname($scriptDir);
    if ($appBaseDir === '/' || $appBaseDir === '\\' || $appBaseDir === '.') {
        $appBaseDir = '';
    }

    $cleanPath = ltrim(str_replace('\\', '/', $photoPath), '/');
    if (strpos($cleanPath, 'momora-AI/') === 0) {
        $cleanPath = substr($cleanPath, strlen('momora-AI/'));
    }

    return $proto . '://' . $host . $appBaseDir . '/' . $cleanPath;
}

$stmt = $pdo->prepare(
    'SELECT u.name, u.email, u.role, u.created_at, u.is_active, p.profile_photo
     FROM users u
     LEFT JOIN profiles p ON p.user_id = u.id
     WHERE u.id = ?'
);
$stmt->execute([$adminId]);
$profile = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$profile) {
    respond(404, [
        'success' => false,
        'message' => 'Admin profile not found'
    ]);
}

$rawPhoto = $profile['profile_photo'] ?? null;
$photoUrl = buildAdminPhotoUrl($rawPhoto);

respond(200, [
    'success' => true,
    'data' => [
        'name' => $profile['name'],
        'email' => $profile['email'],
        'role' => $profile['role'],
        'created_at' => $profile['created_at'],
        'is_active' => (int)$profile['is_active'],
        'profile_photo' => $rawPhoto,
        'profilePhoto' => $rawPhoto,
        'photo_url' => $photoUrl,
        'photoUrl' => $photoUrl
    ]
]);
