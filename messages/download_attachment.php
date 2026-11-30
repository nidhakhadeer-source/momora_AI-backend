<?php
// =============================================================================
// Momora AI - Secure Attachment Download / View Endpoint (GET)
// Endpoint: /messages/download_attachment.php?id=<messageId>
// Ensures RBAC authorization & prevents path traversal
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = authenticateUser($pdo, ['patient', 'doctor']);
$role = $user['role'];
$userId = (int)$user['id'];

$messageId = filter_var($_GET['id'] ?? ($_GET['message_id'] ?? 0), FILTER_VALIDATE_INT);
if (!$messageId || $messageId <= 0) {
    respond(400, [
        'success' => false,
        'message' => 'Invalid attachment request: message ID required'
    ]);
}

$stmt = $pdo->prepare('SELECT * FROM doctor_patient_messages WHERE id = ?');
$stmt->execute([$messageId]);
$message = $stmt->fetch();

if (!$message) {
    respond(404, [
        'success' => false,
        'message' => 'Message or attachment not found'
    ]);
}

// RBAC Check: User must be either the patient or the doctor of this conversation
$isAuthorized = false;
if ($role === 'patient' && (int)$message['patient_id'] === $userId) {
    $isAuthorized = true;
} elseif ($role === 'doctor') {
    if ((int)$message['doctor_id'] === $userId || isDoctorAssignedToPatient($pdo, $userId, (int)$message['patient_id'])) {
        $isAuthorized = true;
    }
}

if (!$isAuthorized) {
    respond(403, [
        'success' => false,
        'message' => 'Access denied: You are not authorized to view this attachment'
    ]);
}

$relPath = $message['attachment_path'];
if (empty($relPath)) {
    respond(404, [
        'success' => false,
        'message' => 'This message does not contain any attachment'
    ]);
}

// Check paths
$candidate1 = realpath(__DIR__ . '/../' . $relPath);
$candidate2 = realpath('C:/xamp/htdocs/momora-AI/' . $relPath);

$resolvedPath = ($candidate1 && file_exists($candidate1)) ? $candidate1 : (($candidate2 && file_exists($candidate2)) ? $candidate2 : null);

if (!$resolvedPath || !file_exists($resolvedPath)) {
    respond(404, [
        'success' => false,
        'message' => 'Attachment file not found on server'
    ]);
}

// Prevent path traversal outside uploads/attachments
$allowedDir1 = realpath(__DIR__ . '/../uploads/attachments');
$allowedDir2 = realpath('C:/xamp/htdocs/momora-AI/uploads/attachments');

$isInAllowedDir = false;
if ($allowedDir1 && strpos($resolvedPath, $allowedDir1) === 0) {
    $isInAllowedDir = true;
}
if ($allowedDir2 && strpos($resolvedPath, $allowedDir2) === 0) {
    $isInAllowedDir = true;
}

if (!$isInAllowedDir) {
    respond(403, [
        'success' => false,
        'message' => 'Security violation: illegal file path'
    ]);
}

// Determine mime type and filename
$mimeType = $message['attachment_mime'] ?: mime_content_type($resolvedPath);
if (!$mimeType || $mimeType === 'application/octet-stream') {
    if ($message['attachment_type'] === 'pdf') {
        $mimeType = 'application/pdf';
    } elseif ($message['attachment_type'] === 'audio') {
        $mimeType = 'audio/mp4';
    } elseif ($message['attachment_type'] === 'image') {
        $mimeType = 'image/jpeg';
    } else {
        $mimeType = 'application/octet-stream';
    }
}

$fileName = $message['attachment_name'] ?: basename($resolvedPath);
$safeFileName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $fileName);
$fileSize = filesize($resolvedPath);

// Clear output buffers
while (ob_get_level()) {
    ob_end_clean();
}

$isDownload = isset($_GET['download']) && $_GET['download'] === '1';
$disposition = $isDownload ? 'attachment' : 'inline';

header('Content-Type: ' . $mimeType);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeFileName . '"');
header('Content-Length: ' . $fileSize);
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');

readfile($resolvedPath);
exit;
