<?php
// =============================================================================
// Momora AI - Reschedule Appointment Endpoint (Patient or Doctor)
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/appointment_actions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method Not Allowed. Use POST.'
    ]);
}

$user = require_auth(['patient', 'doctor']);
handleAppointmentReschedule($pdo, $user, getInput());
