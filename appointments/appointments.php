<?php
// =============================================================================
// Momora AI - Appointments & Booking Calendar Endpoint (GET & POST)
// =============================================================================

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/appointment_notifications.php';

$user = authenticateUser($pdo, 'patient');
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = getInput();
    $doctorName = trim((string)($input['doctorName'] ?? ''));
    $reqDoctorId = filter_var($input['doctorId'] ?? ($input['doctor_id'] ?? null), FILTER_VALIDATE_INT);
    $dateText = trim((string)($input['dateText'] ?? ($input['appointmentDate'] ?? '')));
    $timeText = normalizeAppointmentTime((string)($input['timeText'] ?? ($input['appointmentTime'] ?? '10:30')));
    $isInPerson = isset($input['isInPerson']) ? ($input['isInPerson'] ? 1 : 0) : 1;
    $reqStatus = ucfirst(strtolower(trim((string)($input['status'] ?? 'Confirmed'))));
    $status = in_array($reqStatus, ['Scheduled', 'Confirmed'], true) ? $reqStatus : 'Confirmed';

    $dbToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $apptDate = $dbToday;
    if ($dateText !== '') {
        $parsed = strtotime($dateText);
        if ($parsed === false) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid appointment date format'
            ]);
        }
        $apptDate = date('Y-m-d', $parsed);
    }

    if ($apptDate < $dbToday) {
        respond(400, [
            'success' => false,
            'message' => 'Cannot book an appointment in the past'
        ]);
    }

    // Resolve doctor_id reliably from request, assigned profile, or doctor lookup
    $doctorId = null;
    if ($reqDoctorId !== false && $reqDoctorId > 0) {
        $dChk = $pdo->prepare('SELECT id, name FROM users WHERE id = ? AND role = "doctor" AND is_active = 1 LIMIT 1');
        $dChk->execute([(int)$reqDoctorId]);
        $docRow = $dChk->fetch(PDO::FETCH_ASSOC);
        if ($docRow) {
            $doctorId = (int)$docRow['id'];
            if ($doctorName === '') {
                $doctorName = (string)$docRow['name'];
            }
        }
    }

    if ($doctorId === null && $doctorName !== '') {
        $cleanName = preg_replace('/^dr\.?\s+/i', '', $doctorName);
        $dStmt = $pdo->prepare(
            'SELECT id, name FROM users WHERE role = "doctor" AND is_active = 1 AND (name LIKE ? OR name LIKE ?) LIMIT 1'
        );
        $dStmt->execute(['%' . $doctorName . '%', '%' . $cleanName . '%']);
        $doc = $dStmt->fetch(PDO::FETCH_ASSOC);
        if ($doc) {
            $doctorId = (int)$doc['id'];
            $doctorName = (string)$doc['name'];
        }
    }

    if ($doctorId === null) {
        $pStmt = $pdo->prepare(
            'SELECT u.id, u.name
             FROM profiles p
             JOIN users u ON u.id = p.assigned_doctor_id
             WHERE p.user_id = ? AND u.role = "doctor" AND u.is_active = 1
             LIMIT 1'
        );
        $pStmt->execute([$userId]);
        $assignedDoc = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($assignedDoc) {
            $doctorId = (int)$assignedDoc['id'];
            if ($doctorName === '') {
                $doctorName = (string)$assignedDoc['name'];
            }
        }
    }

    if ($doctorName === '') {
        $doctorName = 'Dr Amelia Chen';
    }

    // Guard against rapid duplicate double-tap booking for exact same slot within 15 seconds
    $dupStmt = $pdo->prepare(
        'SELECT id FROM appointments
         WHERE patient_id = ? AND appointment_date = ? AND appointment_time = ? AND status IN ("Scheduled", "Confirmed")
           AND created_at >= DATE_SUB(NOW(), INTERVAL 15 SECOND)
         ORDER BY id DESC LIMIT 1'
    );
    $dupStmt->execute([$userId, $apptDate, $timeText]);
    $existingRecentId = (int)$dupStmt->fetchColumn();

    if ($existingRecentId > 0) {
        respond(200, [
            'success' => true,
            'message' => 'Appointment already recorded for this slot',
            'data' => [
                'appointmentId' => $existingRecentId,
                'status' => $status,
                'duplicateSuppressed' => true
            ]
        ]);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO appointments (patient_id, doctor_id, doctor_name, appointment_date, appointment_time, is_in_person, appointment_type, location_notes, status)
         VALUES (?, ?, ?, ?, ?, ?, "Antenatal Consultation", "Willow Maternity Clinic · Room 3", ?)'
    );
    $stmt->execute([$userId, $doctorId, $doctorName, $apptDate, $timeText, $isInPerson, $status]);
    $appointmentId = (int)$pdo->lastInsertId();

    $apptStmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ? LIMIT 1');
    $apptStmt->execute([$appointmentId]);
    $createdAppt = $apptStmt->fetch(PDO::FETCH_ASSOC);

    $notifications = [];
    if ($createdAppt) {
        $notifications = notifyAppointmentBooked($pdo, $createdAppt, ($status === 'Confirmed'));
    }

    respond(201, [
        'success' => true,
        'message' => ($status === 'Confirmed')
            ? 'Appointment confirmed successfully'
            : 'Appointment booked successfully',
        'data' => [
            'appointmentId' => $appointmentId,
            'patientId' => $userId,
            'doctorId' => $doctorId,
            'doctorName' => $doctorName,
            'appointmentDate' => $apptDate,
            'appointmentTime' => $timeText,
            'status' => $status,
            'notifications' => $notifications
        ]
    ]);
}

// Opportunistically dispatch upcoming appointment reminders for this patient
try {
    dispatchUpcomingAppointmentReminders($pdo, $userId, 'patient');
} catch (\Throwable $e) {
    error_log('Patient upcoming reminder check skipped: ' . $e->getMessage());
}

// GET Booking Calendar Details + Upcoming Appointments
$stmt = $pdo->prepare(
    'SELECT d.id, d.name, dp.specialty
     FROM profiles p
     JOIN users d ON d.id = p.assigned_doctor_id
     LEFT JOIN doctor_profiles dp ON dp.user_id = d.id
     WHERE p.user_id = ?'
);
$stmt->execute([$userId]);
$docData = $stmt->fetch(PDO::FETCH_ASSOC);

$doctorName = $docData['name'] ?? 'Dr Amelia Chen';
$specialty = ($docData['specialty'] ?? 'Obstetrician') . ' · Willow Maternity Clinic';

$monthTitle = date('F Y');
$availableDates = [];

for ($i = 0; $i < 5; $i++) {
    $targetTime = strtotime("+{$i} days");
    $availableDates[] = [
        'dayOfWeek' => date('D', $targetTime),
        'dayOfMonth' => (int)date('j', $targetTime),
        'isSelected' => ($i === 2)
    ];
}

$timeSlots = ['09:00', '10:30', '14:00'];
$defaultNotes = 'Willow Maternity Clinic · Room 3. Bring your pregnancy notes and recent reports.';

// Fetch upcoming active appointments for this patient
$upStmt = $pdo->prepare(
    'SELECT id, doctor_id, doctor_name, appointment_date, appointment_time, is_in_person, appointment_type, location_notes, status
     FROM appointments
     WHERE patient_id = ?
       AND status IN ("Scheduled", "Confirmed")
       AND appointment_date >= CURDATE()
     ORDER BY appointment_date ASC, appointment_time ASC, id DESC
     LIMIT 20'
);
$upStmt->execute([$userId]);
$upRows = $upStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$upcomingAppointments = [];
foreach ($upRows as $row) {
    $normTime = normalizeAppointmentTime((string)$row['appointment_time']);
    $upcomingAppointments[] = [
        'id' => (int)$row['id'],
        'doctorId' => $row['doctor_id'] !== null ? (int)$row['doctor_id'] : null,
        'doctorName' => (string)$row['doctor_name'],
        'appointmentDate' => (string)$row['appointment_date'],
        'appointmentTime' => $normTime,
        'formattedDate' => date('D, d M Y', strtotime((string)$row['appointment_date'])),
        'isInPerson' => (bool)$row['is_in_person'],
        'appointmentType' => (string)($row['appointment_type'] ?: 'Antenatal Consultation'),
        'locationNotes' => (string)($row['location_notes'] ?: 'Willow Maternity Clinic · Room 3'),
        'status' => (string)$row['status']
    ];
}

respond(200, [
    'success' => true,
    'data' => [
        'doctorName' => $doctorName,
        'doctorSpecialty' => $specialty,
        'monthTitle' => $monthTitle,
        'availableDates' => $availableDates,
        'availableTimeSlots' => $timeSlots,
        'defaultType' => 'Routine antenatal check',
        'defaultLocationNotes' => $defaultNotes,
        'upcomingAppointments' => $upcomingAppointments
    ]
]);
