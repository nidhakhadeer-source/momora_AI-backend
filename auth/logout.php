<?php
// =============================================================================
// Momora AI - User Logout Endpoint
// Invalidates the current authentication token on the server without touching user data.
// Endpoint: /auth/logout.php
// =============================================================================

require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    respond(405, [
        'success' => false,
        'message' => 'Use POST or DELETE method'
    ]);
}

$token = getBearerToken();
if (!empty($token)) {
    try {
        $delStmt = $pdo->prepare('DELETE FROM user_tokens WHERE token = ?');
        $delStmt->execute([$token]);
    } catch (PDOException $e) {
        respond(500, [
            'success' => false,
            'message' => 'Failed to invalidate session token'
        ]);
    }
}

respond(200, [
    'success' => true,
    'message' => 'Logged out successfully'
]);
