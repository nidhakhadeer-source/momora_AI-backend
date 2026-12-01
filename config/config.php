<?php
// =============================================================================
// Momora AI - Central Backend Configuration & Security Helper
// =============================================================================

// Headers & CORS
require_once __DIR__ . '/env.php';

// Consistent Canonical Timezone: UTC for all backend calculations and timestamps
date_default_timezone_set('UTC');

// Ensure PHP errors are never rendered as raw HTML in API responses
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

// Global exception handler ensuring all uncaught exceptions output valid JSON
set_exception_handler(function ($e) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

// Handle preflight requests
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Database Credentials (Local XAMPP environment)
$dbHost = 'localhost';
$dbName = 'momora_ai';
$dbUser = 'root';
$dbPass = '';

try {
    $pdo = new PDO(
        "mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed'
    ]);
    exit;
}

/**
 * Standard JSON Response helper
 */
function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Parse input from JSON body, POST, or GET
 */
function getInput() {
    $raw = file_get_contents('php://input');
    $jsonData = json_decode($raw, true);
    if (is_array($jsonData)) {
        return array_merge($_REQUEST, $jsonData);
    }
    return $_REQUEST;
}

/**
 * Extract Bearer token from HTTP headers or input
 */
function getBearerToken() {
    $headers = null;
    if (isset($_SERVER['Authorization'])) {
        $headers = trim($_SERVER['Authorization']);
    } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
    } elseif (function_exists('apache_request_headers')) {
        $requestHeaders = apache_request_headers();
        $requestHeaders = array_combine(
            array_map('ucwords', array_keys($requestHeaders)),
            array_values($requestHeaders)
        );
        if (isset($requestHeaders['Authorization'])) {
            $headers = trim($requestHeaders['Authorization']);
        }
    }

    if (!empty($headers)) {
        if (preg_match('/Bearer\s(\S+)/i', $headers, $matches)) {
            return $matches[1];
        }
    }

    // Also support token in parameter for flexible Android query
    $input = getInput();
    if (!empty($input['token'])) {
        return trim($input['token']);
    }

    return null;
}

/**
 * Authenticate user strictly via server-side Bearer token.
 * Rejects missing, invalid, or expired tokens with HTTP 401 and never trusts client-supplied user_id.
 */
function authenticateUser($pdo, $requiredRole = null) {
    $token = getBearerToken();

    if (empty($token)) {
        respond(401, [
            'success' => false,
            'message' => 'Unauthorized: Please provide a valid authentication token'
        ]);
    }

    $stmt = $pdo->prepare(
        'SELECT t.id AS token_id, t.expires_at, u.id, u.name, u.email, u.role, u.is_active
         FROM user_tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token = ?
         LIMIT 1'
    );
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(401, [
            'success' => false,
            'message' => 'Unauthorized: Invalid authentication token'
        ]);
    }

    $expiryEpoch = strtotime($user['expires_at'] . ' UTC');
    if ($expiryEpoch === false || $expiryEpoch <= time()) {
        respond(401, [
            'success' => false,
            'message' => 'Your session has expired. Please log in again.'
        ]);
    }

    if ((int)$user['is_active'] !== 1) {
        respond(403, [
            'success' => false,
            'message' => 'Account access has been deactivated by administrator'
        ]);
    }

    if ($requiredRole !== null) {
        $allowed = array_map('strtolower', is_array($requiredRole) ? $requiredRole : [$requiredRole]);
        if (!in_array(strtolower((string)$user['role']), $allowed, true)) {
            respond(403, [
                'success' => false,
                'message' => 'Forbidden: You do not have permission to access this resource'
            ]);
        }
    }

    return $user;
}

/**
 * Generate secure session token expiring strictly 30 days (UTC) after issuance.
 */
function generateUserToken($pdo, $userId, $deviceInfo = 'Android Device') {
    $token = bin2hex(random_bytes(32));
    $expiryEpoch = time() + (30 * 86400);
    $expiresAtSql = gmdate('Y-m-d H:i:s', $expiryEpoch);
    $expiresAtIso = gmdate('Y-m-d\TH:i:s\Z', $expiryEpoch);

    $stmt = $pdo->prepare(
        'INSERT INTO user_tokens (user_id, token, device_info, expires_at, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $stmt->execute([$userId, $token, $deviceInfo, $expiresAtSql]);

    return [
        'token' => $token,
        'expires_at' => $expiresAtIso,
        'expires_in_seconds' => 30 * 86400
    ];
}

/**
 * Global authentication helper matching require_auth signature
 */
function require_auth($requiredRole = null) {
    global $pdo;
    return authenticateUser($pdo, $requiredRole);
}

/**
 * Global helper to compute gestational age string e.g. "28w 3d"
 */
function computeGestationalAge($lmp = null, $edd = null, $weeks = null, $days = null) {
    if ($weeks !== null && (int)$weeks > 0) {
        $d = ($days !== null && (int)$days >= 0) ? (int)$days : 0;
        return "{$weeks}w {$d}d";
    }
    if (!empty($lmp)) {
        $lmpTime = strtotime($lmp);
        if ($lmpTime !== false && $lmpTime <= time()) {
            $diffDays = (int)floor((time() - $lmpTime) / 86400);
            $w = (int)floor($diffDays / 7);
            $d = $diffDays % 7;
            if ($w >= 1 && $w <= 42) {
                return "{$w}w {$d}d";
            }
        }
    }
    if (!empty($edd)) {
        $eddTime = strtotime($edd);
        if ($eddTime !== false) {
            $totalDays = 280; // 40 weeks
            $daysLeft = (int)floor(($eddTime - time()) / 86400);
            $gestDays = $totalDays - $daysLeft;
            if ($gestDays >= 0 && $gestDays <= 300) {
                $w = (int)floor($gestDays / 7);
                $d = $gestDays % 7;
                return "{$w}w {$d}d";
            }
        }
    }
    return '';
}

function isDoctorAssignedToPatient(PDO $pdo, int $doctorId, int $patientId): bool {
    if ($doctorId <= 0 || $patientId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM profiles WHERE user_id = ? AND assigned_doctor_id = ? LIMIT 1');
    $stmt->execute([$patientId, $doctorId]);
    if ($stmt->fetchColumn()) {
        return true;
    }
    $apptStmt = $pdo->prepare('SELECT 1 FROM appointments WHERE patient_id = ? AND doctor_id = ? LIMIT 1');
    $apptStmt->execute([$patientId, $doctorId]);
    if ($apptStmt->fetchColumn()) {
        return true;
    }
    $convStmt = $pdo->prepare('SELECT 1 FROM doctor_patient_conversations WHERE patient_id = ? AND doctor_id = ? LIMIT 1');
    $convStmt->execute([$patientId, $doctorId]);
    return (bool)$convStmt->fetchColumn();
}
