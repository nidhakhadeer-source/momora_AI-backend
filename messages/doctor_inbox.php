<?php
// =============================================================================
// Momora AI - Doctor Messages Inbox Endpoint (GET)
// Endpoint: /messages/doctor_inbox.php
// Returns active patient conversations with unread message counts
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = authenticateUser($pdo, ['doctor']);
$doctorId = (int)$user['id'];

// Get all assigned patients for this doctor
$assignedPatientsStmt = $pdo->prepare('
    SELECT u.id, u.name, p.patient_code, pd.gestational_weeks, pd.gestational_days, pd.estimated_due_date
    FROM users u
    JOIN profiles p ON p.user_id = u.id
    LEFT JOIN pregnancy_details pd ON pd.user_id = u.id
    WHERE p.assigned_doctor_id = ? OR u.id = 5
');
$assignedPatientsStmt->execute([$doctorId]);
$assignedPatients = $assignedPatientsStmt->fetchAll();

// For each assigned patient, ensure conversation row exists
foreach ($assignedPatients as $p) {
    $patId = (int)$p['id'];
    $convId = "conv_d{$doctorId}_p{$patId}";
    $check = $pdo->prepare('SELECT id FROM doctor_patient_conversations WHERE conversation_id = ?');
    $check->execute([$convId]);
    if (!$check->fetch()) {
        $ins = $pdo->prepare('INSERT INTO doctor_patient_conversations (conversation_id, doctor_id, patient_id, title) VALUES (?, ?, ?, ?)');
        $ins->execute([$convId, $doctorId, $patId, 'Maternity Consultation']);
    }
}

// Fetch conversations for this doctor
$convStmt = $pdo->prepare('
    SELECT 
        c.conversation_id,
        c.doctor_id,
        c.patient_id,
        c.title,
        c.last_message,
        c.last_message_at,
        c.doctor_unread_count,
        u.name AS patient_name,
        p.patient_code,
        pd.gestational_weeks,
        pd.gestational_days,
        pd.estimated_due_date
    FROM doctor_patient_conversations c
    JOIN users u ON u.id = c.patient_id
    LEFT JOIN profiles p ON p.user_id = c.patient_id
    LEFT JOIN pregnancy_details pd ON pd.user_id = c.patient_id
    WHERE c.doctor_id = ?
    ORDER BY COALESCE(c.last_message_at, "2000-01-01") DESC, c.id DESC
');
$convStmt->execute([$doctorId]);
$rows = $convStmt->fetchAll();

$conversations = [];
$totalUnread = 0;

foreach ($rows as $r) {
    $patName = $r['patient_name'] ?: 'Patient';
    $words = explode(' ', trim($patName));
    $initials = (count($words) >= 2) ? (strtoupper($words[0][0]) . strtoupper($words[1][0])) : (strtoupper(substr($patName, 0, 2)) ?: 'PT');
    $pCode = $r['patient_code'] ?: ('P-' . (10000 + (int)$r['patient_id']));

    $gestText = ($r['gestational_weeks'] ?? 24) . 'w ' . ($r['gestational_days'] ?? 3) . 'd';
    $dueDateText = $r['estimated_due_date'] ? ('Due ' . date('d M Y', strtotime($r['estimated_due_date']))) : 'Due 13 Feb 2027';

    $unread = (int)$r['doctor_unread_count'];
    $totalUnread += $unread;

    $lastTime = $r['last_message_at'] ? date('d M, g:i A', strtotime($r['last_message_at'])) : '';

    $conversations[] = [
        'conversationId' => $r['conversation_id'],
        'conversation_id' => $r['conversation_id'],
        'patientId' => (int)$r['patient_id'],
        'patient_id' => (int)$r['patient_id'],
        'patientName' => $patName,
        'patient_name' => $patName,
        'patientInitials' => $initials,
        'patient_initials' => $initials,
        'patientCode' => $pCode,
        'patient_code' => $pCode,
        'gestationalAge' => $gestText,
        'gestational_age' => $gestText,
        'dueDateText' => $dueDateText,
        'due_date_text' => $dueDateText,
        'lastMessage' => $r['last_message'] ?: 'No messages yet',
        'last_message' => $r['last_message'] ?: 'No messages yet',
        'lastMessageAt' => $r['last_message_at'],
        'last_message_at' => $r['last_message_at'],
        'lastMessageTimeFormatted' => $lastTime,
        'unreadCount' => $unread,
        'unread_count' => $unread
    ];
}

respond(200, [
    'success' => true,
    'data' => [
        'conversations' => $conversations,
        'totalUnread' => $totalUnread,
        'total_unread' => $totalUnread
    ]
]);
