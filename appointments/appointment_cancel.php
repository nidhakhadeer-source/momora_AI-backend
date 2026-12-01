<?php
// =============================================================================
// Momora AI - Cancel Appointment Endpoint (Patient or Doctor)
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/appointment_actions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    respond(405, [
        'success' => false,
        'message' => 'Method Not Allowed. Use POST or DELETE.'
    ]);
}

$user = require_auth(['patient', 'doctor']);
handleAppointmentCancel($pdo, $user, getInput());
