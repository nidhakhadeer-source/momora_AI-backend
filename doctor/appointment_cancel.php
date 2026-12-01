<?php
// =============================================================================
// Momora AI - Doctor Cancel Appointment Endpoint
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../appointments/appointment_actions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    respond(405, [
        'success' => false,
        'message' => 'Method Not Allowed. Use POST or DELETE.'
    ]);
}

$user = require_auth(['doctor']);
handleAppointmentCancel($pdo, $user, getInput());
