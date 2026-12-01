<?php
// =============================================================================
// Momora AI - Upcoming Appointment Reminders Dispatcher (HTTP & CLI)
// Evaluates active Scheduled/Confirmed appointments within the next 24 hours
// and dispatches deduplicated database + FCM notifications to Patient & Doctor.
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/appointment_notifications.php';

if (PHP_SAPI === 'cli') {
    $result = dispatchUpcomingAppointmentReminders($pdo, null, null, 24);
    echo json_encode(['success' => true, 'data' => $result], JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

$authUser = authenticateUser($pdo);
$authUserId = (int)$authUser['id'];
$authRole = strtolower(trim((string)$authUser['role']));

$input = getInput();
$windowHours = isset($input['window_hours']) ? max(1, min(72, (int)$input['window_hours'])) : 24;
$scope = strtolower(trim((string)($input['scope'] ?? ($_GET['scope'] ?? 'self'))));

if ($authRole === 'admin' && $scope === 'all') {
    $result = dispatchUpcomingAppointmentReminders($pdo, null, null, $windowHours);
} else {
    $result = dispatchUpcomingAppointmentReminders($pdo, $authUserId, $authRole, $windowHours);
}

respond(200, [
    'success' => true,
    'message' => 'Upcoming appointment reminders evaluated',
    'data' => $result
]);
