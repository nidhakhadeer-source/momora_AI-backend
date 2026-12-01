<?php
// =============================================================================
// Momora AI - Shared Appointment Notification & Deduplication Helper
// Centralizes recipient resolution, database notification inserts, FCM HTTP v1
// dispatch, duplicate prevention, and upcoming appointment reminder triggers.
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../notifications/fcm_service.php';

/**
 * Ensure the appointment notification deduplication table exists.
 */
function ensureAppointmentNotificationLogTable(PDO $pdo): void {
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS appointment_notification_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            appointment_id INT NOT NULL,
            user_id INT NOT NULL,
            event_key VARCHAR(120) NOT NULL,
            notification_id INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_appt_user_event (appointment_id, user_id, event_key),
            KEY idx_appt_id (appointment_id),
            KEY idx_user_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $initialized = true;
}

/**
 * Format a doctor name cleanly without duplicating the "Dr" prefix.
 */
function formatDoctorDisplayName(string $name): string {
    $clean = trim($name);
    if ($clean === '') {
        return 'Your Doctor';
    }
    if (preg_match('/^dr\.?\s+/i', $clean)) {
        return $clean;
    }
    return 'Dr. ' . $clean;
}

/**
 * Normalize appointment time string to HH:MM (24-hour) when recognizable.
 */
function normalizeAppointmentTime(string $timeStr): string {
    $clean = trim($timeStr);
    if ($clean === '') {
        return '10:30';
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $clean, $m)) {
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }
    $ts = strtotime($clean);
    if ($ts !== false) {
        return date('H:i', $ts);
    }
    return $clean;
}

/**
 * Resolve verified Patient and Doctor recipient records from the appointment row.
 */
function resolveAppointmentRecipients(PDO $pdo, array $appointment): array {
    $patientId = (int)($appointment['patient_id'] ?? 0);
    $doctorId = (int)($appointment['doctor_id'] ?? 0);
    $doctorNameRaw = trim((string)($appointment['doctor_name'] ?? ''));

    // Backfill doctor_id from profiles or doctor user lookup if missing on legacy rows
    if ($doctorId <= 0 && $patientId > 0) {
        $pStmt = $pdo->prepare('SELECT assigned_doctor_id FROM profiles WHERE user_id = ? LIMIT 1');
        $pStmt->execute([$patientId]);
        $assignedId = (int)$pStmt->fetchColumn();
        if ($assignedId > 0) {
            $doctorId = $assignedId;
        }
    }
    if ($doctorId <= 0 && $doctorNameRaw !== '') {
        $cleanDocName = preg_replace('/^dr\.?\s+/i', '', $doctorNameRaw);
        $dStmt = $pdo->prepare(
            'SELECT id FROM users WHERE role = "doctor" AND is_active = 1 AND (name LIKE ? OR name LIKE ?) LIMIT 1'
        );
        $dStmt->execute(['%' . $doctorNameRaw . '%', '%' . $cleanDocName . '%']);
        $foundDocId = (int)$dStmt->fetchColumn();
        if ($foundDocId > 0) {
            $doctorId = $foundDocId;
        }
    }
    if ($doctorId > 0 && empty($appointment['doctor_id']) && !empty($appointment['id'])) {
        $fixStmt = $pdo->prepare('UPDATE appointments SET doctor_id = ? WHERE id = ? AND (doctor_id IS NULL OR doctor_id = 0)');
        $fixStmt->execute([$doctorId, (int)$appointment['id']]);
    }

    $patient = null;
    if ($patientId > 0) {
        $stmt = $pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$patientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && strtolower((string)$row['role']) === 'patient' && (int)$row['is_active'] === 1) {
            $patient = $row;
        }
    }

    $doctor = null;
    if ($doctorId > 0) {
        $stmt = $pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$doctorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && strtolower((string)$row['role']) === 'doctor' && (int)$row['is_active'] === 1) {
            $doctor = $row;
        }
    }

    return [
        'patient' => $patient,
        'doctor' => $doctor,
        'patient_id' => $patient ? (int)$patient['id'] : 0,
        'patient_name' => $patient ? trim((string)$patient['name']) : 'Patient',
        'doctor_id' => $doctor ? (int)$doctor['id'] : 0,
        'doctor_name' => formatDoctorDisplayName($doctor['name'] ?? $doctorNameRaw)
    ];
}

/**
 * Insert a notification record and dispatch an FCM push notification to one verified recipient.
 * Enforces role verification and atomic deduplication when $dedupEventKey is supplied.
 */
function dispatchSingleAppointmentNotification(
    PDO $pdo,
    array $appointment,
    array $recipients,
    int $recipientUserId,
    string $expectedRole,
    string $title,
    string $subtitle,
    string $detailText,
    string $targetScreen,
    ?string $dedupEventKey = null
): array {
    $appointmentId = (int)($appointment['id'] ?? 0);
    if ($appointmentId <= 0 || $recipientUserId <= 0) {
        return ['sent_count' => 0, 'skipped' => true, 'reason' => 'Missing appointment or recipient ID'];
    }

    // Verify recipient exists, is active, and matches the expected role
    $uStmt = $pdo->prepare('SELECT id, role, is_active FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$recipientUserId]);
    $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
    if (!$uRow || (int)$uRow['is_active'] !== 1 || strtolower((string)$uRow['role']) !== strtolower($expectedRole)) {
        return ['sent_count' => 0, 'skipped' => true, 'reason' => 'Recipient inactive or role mismatch'];
    }

    // Atomic duplicate guard per (appointment_id, user_id, event_key)
    if ($dedupEventKey !== null && $dedupEventKey !== '') {
        ensureAppointmentNotificationLogTable($pdo);
        $logStmt = $pdo->prepare(
            'INSERT IGNORE INTO appointment_notification_log (appointment_id, user_id, event_key)
             VALUES (?, ?, ?)'
        );
        $logStmt->execute([$appointmentId, $recipientUserId, $dedupEventKey]);
        if ($logStmt->rowCount() === 0) {
            return ['sent_count' => 0, 'skipped_duplicate' => true, 'event_key' => $dedupEventKey];
        }
    }

    $patientIdVal = $recipients['patient_id'] > 0 ? $recipients['patient_id'] : null;
    $patientNameVal = $recipients['patient_name'] ?? null;
    $doctorIdVal = $recipients['doctor_id'] > 0 ? $recipients['doctor_id'] : null;
    $doctorNameVal = $recipients['doctor_name'] ?? null;

    $notifStmt = $pdo->prepare(
        'INSERT INTO notifications (
            user_id, title, subtitle, detail_text, type, is_new, is_read,
            target_screen, related_patient_id, related_patient_name,
            related_doctor_id, related_doctor_name, created_at
         ) VALUES (?, ?, ?, ?, "APPOINTMENT", 1, 0, ?, ?, ?, ?, ?, NOW())'
    );
    $notifStmt->execute([
        $recipientUserId,
        $title,
        $subtitle,
        $detailText,
        $targetScreen,
        $patientIdVal,
        $patientNameVal,
        $doctorIdVal,
        $doctorNameVal
    ]);
    $notifId = (int)$pdo->lastInsertId();

    if ($dedupEventKey !== null && $dedupEventKey !== '') {
        $updLog = $pdo->prepare(
            'UPDATE appointment_notification_log SET notification_id = ?
             WHERE appointment_id = ? AND user_id = ? AND event_key = ?'
        );
        $updLog->execute([$notifId, $appointmentId, $recipientUserId, $dedupEventKey]);
    }

    $extraPayload = [
        'expected_role'       => strtolower($expectedRole),
        'appointment_id'      => (string)$appointmentId,
        'appointment_date'    => (string)($appointment['appointment_date'] ?? ''),
        'appointment_time'    => normalizeAppointmentTime((string)($appointment['appointment_time'] ?? '')),
        'appointment_status'  => (string)($appointment['status'] ?? ''),
        'appointment_event'   => (string)($dedupEventKey ?? ''),
        'patient_id'          => (string)($patientIdVal ?? ''),
        'patient_name'        => (string)($patientNameVal ?? ''),
        'doctor_id'           => (string)($doctorIdVal ?? ''),
        'doctor_name'         => (string)($doctorNameVal ?? ''),
        'extra_target_screen' => $targetScreen
    ];

    $fcmResult = ['sent_count' => 0];
    try {
        $fcmResult = sendFcmNotificationToUser(
            $pdo,
            $recipientUserId,
            $title,
            $subtitle,
            $detailText,
            'APPOINTMENT',
            $notifId,
            $targetScreen,
            $extraPayload
        );
    } catch (\Throwable $e) {
        error_log('Appointment FCM dispatch error: ' . $e->getMessage());
        $fcmResult = ['sent_count' => 0, 'error' => $e->getMessage()];
    }

    return [
        'notification_id' => $notifId,
        'recipient_user_id' => $recipientUserId,
        'expected_role' => strtolower($expectedRole),
        'target_screen' => $targetScreen,
        'event_key' => $dedupEventKey,
        'fcm' => $fcmResult
    ];
}

/**
 * Notify patient (confirmed) and/or doctor (new booking) after a new appointment is inserted.
 */
function notifyAppointmentBooked(PDO $pdo, array $appointment, bool $notifyPatientConfirmed = true): array {
    $recipients = resolveAppointmentRecipients($pdo, $appointment);
    $apptDate = (string)($appointment['appointment_date'] ?? date('Y-m-d'));
    $apptTime = normalizeAppointmentTime((string)($appointment['appointment_time'] ?? '10:30'));
    $dateFormatted = date('d M Y', strtotime($apptDate));
    $modeStr = !empty($appointment['is_in_person']) ? 'In person' : 'Video visit';
    $location = trim((string)($appointment['location_notes'] ?? '')) ?: 'Willow Maternity Clinic · Room 3';
    $detailText = "{$location} · {$modeStr}";

    $results = [];

    if ($notifyPatientConfirmed && !empty($recipients['patient_id'])) {
        $results['patient'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['patient_id'],
            'patient',
            'Your appointment is confirmed',
            "{$recipients['doctor_name']} · {$dateFormatted}, {$apptTime}",
            $detailText,
            'appointments',
            'CONFIRMED'
        );
    }

    if (!empty($recipients['doctor_id'])) {
        $results['doctor'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['doctor_id'],
            'doctor',
            'New appointment booked',
            "{$recipients['patient_name']} booked an appointment for {$dateFormatted}, {$apptTime}",
            $detailText,
            'doctor_schedule',
            'BOOKED'
        );
    }

    return $results;
}

/**
 * Notify the patient when an existing Scheduled appointment is confirmed.
 */
function notifyAppointmentConfirmed(PDO $pdo, array $appointment): array {
    $recipients = resolveAppointmentRecipients($pdo, $appointment);
    if (empty($recipients['patient_id'])) {
        return [];
    }

    $apptDate = (string)($appointment['appointment_date'] ?? date('Y-m-d'));
    $apptTime = normalizeAppointmentTime((string)($appointment['appointment_time'] ?? '10:30'));
    $dateFormatted = date('d M Y', strtotime($apptDate));
    $modeStr = !empty($appointment['is_in_person']) ? 'In person' : 'Video visit';
    $location = trim((string)($appointment['location_notes'] ?? '')) ?: 'Willow Maternity Clinic · Room 3';

    return [
        'patient' => dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['patient_id'],
            'patient',
            'Your appointment is confirmed',
            "{$recipients['doctor_name']} · {$dateFormatted}, {$apptTime}",
            "{$location} · {$modeStr}",
            'appointments',
            'CONFIRMED'
        )
    ];
}

/**
 * Notify both Patient and Doctor when an appointment is rescheduled.
 */
function notifyAppointmentRescheduled(
    PDO $pdo,
    array $appointment,
    string $previousDate,
    string $previousTime
): array {
    $recipients = resolveAppointmentRecipients($pdo, $appointment);
    $newDate = (string)($appointment['appointment_date'] ?? date('Y-m-d'));
    $newTime = normalizeAppointmentTime((string)($appointment['appointment_time'] ?? '10:30'));
    $prevTimeNorm = normalizeAppointmentTime($previousTime);

    $newDateFormatted = date('d M Y', strtotime($newDate));
    $prevDateFormatted = date('d M Y', strtotime($previousDate));
    $eventKey = "RESCHEDULED_{$previousDate}_{$prevTimeNorm}_TO_{$newDate}_{$newTime}";

    $results = [];

    if (!empty($recipients['patient_id'])) {
        $results['patient'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['patient_id'],
            'patient',
            'Appointment Rescheduled',
            "{$recipients['doctor_name']} · {$newDateFormatted}, {$newTime}",
            "Your appointment was rescheduled from {$prevDateFormatted} at {$prevTimeNorm} to {$newDateFormatted} at {$newTime}.",
            'appointments',
            $eventKey
        );
    }

    if (!empty($recipients['doctor_id'])) {
        $results['doctor'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['doctor_id'],
            'doctor',
            'Appointment Rescheduled',
            "{$recipients['patient_name']} · {$newDateFormatted}, {$newTime}",
            "Appointment with {$recipients['patient_name']} was moved from {$prevDateFormatted} at {$prevTimeNorm} to {$newDateFormatted} at {$newTime}.",
            'doctor_schedule',
            $eventKey
        );
    }

    return $results;
}

/**
 * Notify both Patient and Doctor when an appointment is cancelled.
 */
function notifyAppointmentCancelled(
    PDO $pdo,
    array $appointment,
    string $cancelledByRole = 'patient'
): array {
    $recipients = resolveAppointmentRecipients($pdo, $appointment);
    $apptDate = (string)($appointment['appointment_date'] ?? date('Y-m-d'));
    $apptTime = normalizeAppointmentTime((string)($appointment['appointment_time'] ?? '10:30'));
    $dateFormatted = date('d M Y', strtotime($apptDate));
    $byRole = strtolower(trim($cancelledByRole));
    $eventKey = 'CANCELLED';

    $results = [];

    if (!empty($recipients['patient_id'])) {
        $patientDetail = ($byRole === 'doctor')
            ? "Your appointment with {$recipients['doctor_name']} on {$dateFormatted} at {$apptTime} was cancelled by the clinic."
            : "Your appointment with {$recipients['doctor_name']} on {$dateFormatted} at {$apptTime} has been cancelled.";

        $results['patient'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['patient_id'],
            'patient',
            'Appointment Cancelled',
            "{$recipients['doctor_name']} · {$dateFormatted}, {$apptTime}",
            $patientDetail,
            'appointments',
            $eventKey
        );
    }

    if (!empty($recipients['doctor_id'])) {
        $doctorDetail = ($byRole === 'patient')
            ? "{$recipients['patient_name']} cancelled their appointment scheduled for {$dateFormatted} at {$apptTime}."
            : "The appointment with {$recipients['patient_name']} scheduled for {$dateFormatted} at {$apptTime} has been cancelled.";

        $results['doctor'] = dispatchSingleAppointmentNotification(
            $pdo,
            $appointment,
            $recipients,
            $recipients['doctor_id'],
            'doctor',
            'Appointment Cancelled',
            "{$recipients['patient_name']} · {$dateFormatted}, {$apptTime}",
            $doctorDetail,
            'doctor_schedule',
            $eventKey
        );
    }

    return $results;
}

/**
 * Check for upcoming appointments within the next $windowHours hours and dispatch
 * deduplicated notifications to Patient and Doctor recipients.
 * If $onlyUserId is set, only evaluates/notifies appointments involving that user/role.
 */
function dispatchUpcomingAppointmentReminders(
    PDO $pdo,
    ?int $onlyUserId = null,
    ?string $onlyRole = null,
    int $windowHours = 24
): array {
    ensureAppointmentNotificationLogTable($pdo);

    $sql = 'SELECT a.*,
                   TIMESTAMPDIFF(SECOND, NOW(), STR_TO_DATE(CONCAT(a.appointment_date, " ", LEFT(a.appointment_time, 5)), "%Y-%m-%d %H:%i")) AS seconds_until
            FROM appointments a
            WHERE a.status IN ("Scheduled", "Confirmed")
              AND a.appointment_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)';

    $params = [];
    if ($onlyUserId !== null && $onlyUserId > 0) {
        $r = strtolower(trim((string)$onlyRole));
        if ($r === 'patient') {
            $sql .= ' AND a.patient_id = ?';
            $params[] = $onlyUserId;
        } elseif ($r === 'doctor') {
            $sql .= ' AND a.doctor_id = ?';
            $params[] = $onlyUserId;
        } else {
            $sql .= ' AND (a.patient_id = ? OR a.doctor_id = ?)';
            $params[] = $onlyUserId;
            $params[] = $onlyUserId;
        }
    }

    $sql .= ' ORDER BY a.appointment_date ASC, a.appointment_time ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $maxSeconds = max(60, $windowHours * 3600);
    $sent = [];
    $evaluated = 0;

    foreach ($rows as $row) {
        $secondsUntil = isset($row['seconds_until']) ? (int)$row['seconds_until'] : null;
        if ($secondsUntil === null || $secondsUntil <= 0 || $secondsUntil > $maxSeconds) {
            continue;
        }

        $evaluated++;
        $recipients = resolveAppointmentRecipients($pdo, $row);
        $apptDate = (string)$row['appointment_date'];
        $apptTime = normalizeAppointmentTime((string)$row['appointment_time']);
        $dateFormatted = date('d M Y', strtotime($apptDate));
        $modeStr = !empty($row['is_in_person']) ? 'In person' : 'Video visit';
        $location = trim((string)($row['location_notes'] ?? '')) ?: 'Willow Maternity Clinic · Room 3';
        $eventKey = "UPCOMING_{$apptDate}_{$apptTime}";
        $roleFilter = strtolower(trim((string)$onlyRole));

        $shouldNotifyPatient = ($onlyUserId === null || $onlyUserId <= 0 || ($recipients['patient_id'] === $onlyUserId && ($roleFilter === '' || $roleFilter === 'patient')));
        $shouldNotifyDoctor = ($onlyUserId === null || $onlyUserId <= 0 || ($recipients['doctor_id'] === $onlyUserId && ($roleFilter === '' || $roleFilter === 'doctor')));

        if ($shouldNotifyPatient && !empty($recipients['patient_id'])) {
            $res = dispatchSingleAppointmentNotification(
                $pdo,
                $row,
                $recipients,
                $recipients['patient_id'],
                'patient',
                'Upcoming appointment reminder',
                "{$recipients['doctor_name']} · {$dateFormatted}, {$apptTime}",
                "You have an upcoming {$modeStr} appointment at {$location}.",
                'appointments',
                $eventKey
            );
            if (empty($res['skipped_duplicate'])) {
                $sent[] = $res;
            }
        }

        if ($shouldNotifyDoctor && !empty($recipients['doctor_id'])) {
            $visitType = trim((string)($row['appointment_type'] ?? '')) ?: 'Antenatal consultation';
            $res = dispatchSingleAppointmentNotification(
                $pdo,
                $row,
                $recipients,
                $recipients['doctor_id'],
                'doctor',
                'Upcoming appointment reminder',
                "{$recipients['patient_name']} · {$dateFormatted}, {$apptTime}",
                "Upcoming {$visitType} ({$modeStr}) with {$recipients['patient_name']} on {$dateFormatted} at {$apptTime}.",
                'doctor_schedule',
                $eventKey
            );
            if (empty($res['skipped_duplicate'])) {
                $sent[] = $res;
            }
        }
    }

    return [
        'evaluated_upcoming_count' => $evaluated,
        'dispatched_count' => count($sent),
        'dispatched' => $sent
    ];
}
