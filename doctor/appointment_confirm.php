<?php
// =============================================================================
// Momora AI - Doctor Confirm Appointment Endpoint
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../appointments/appointment_actions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method Not Allowed. Use POST.'
    ]);
}

$user = require_auth(['doctor']);
handleAppointmentConfirm($pdo, $user, getInput());
