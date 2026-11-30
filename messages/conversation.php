<?php
// =============================================================================
// Momora AI - Patient & Doctor Conversation Endpoint (GET)
// Endpoint: /messages/conversation.php
// Supports: Both patient and doctor roles
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = authenticateUser($pdo, ['patient', 'doctor']);
$role = $user['role'];
$userId = (int)$user['id'];

if ($role === 'patient') {
    $patientId = $userId;

    // 1. Retrieve assigned doctor from profile
    $profStmt = $pdo->prepare('SELECT assigned_doctor_id FROM profiles WHERE user_id = ?');
    $profStmt->execute([$patientId]);
    $assignedDoctorId = (int)$profStmt->fetchColumn();

    // 2. If not yet assigned in profiles, check appointments
    if ($assignedDoctorId <= 0) {
        $apptStmt = $pdo->prepare('SELECT doctor_id FROM appointments WHERE patient_id = ? AND doctor_id IS NOT NULL AND doctor_id > 0 ORDER BY appointment_date DESC, id DESC LIMIT 1');
        $apptStmt->execute([$patientId]);
        $assignedDoctorId = (int)$apptStmt->fetchColumn();
        if ($assignedDoctorId > 0) {
            $upd = $pdo->prepare('UPDATE profiles SET assigned_doctor_id = ? WHERE user_id = ? AND (assigned_doctor_id IS NULL OR assigned_doctor_id = 0)');
            $upd->execute([$assignedDoctorId, $patientId]);
        }
    }

    // 3. Fetch patient details first
    $patStmt = $pdo->prepare('SELECT u.id, u.name, u.email, p.patient_code, pd.gestational_weeks, pd.gestational_days, pd.estimated_due_date FROM users u LEFT JOIN profiles p ON p.user_id = u.id LEFT JOIN pregnancy_details pd ON pd.user_id = u.id WHERE u.id = ?');
    $patStmt->execute([$patientId]);
    $pat = $patStmt->fetch();
    $patientName = $pat['name'] ?? 'Mama';
    $words = explode(' ', trim($patientName));
    $patientInitials = (count($words) >= 2) ? (strtoupper($words[0][0]) . strtoupper($words[1][0])) : (strtoupper(substr($patientName, 0, 2)) ?: 'PT');
    $patientCode = $pat['patient_code'] ?: ('P-' . (10000 + $patientId));
    $gestText = ($pat['gestational_weeks'] ?? 24) . 'w ' . ($pat['gestational_days'] ?? 3) . 'd';
    $dueDateText = $pat['estimated_due_date'] ? ('Due ' . date('d M Y', strtotime($pat['estimated_due_date']))) : 'Due 13 Feb 2027';

    // 4. If no doctor assigned at all:
    if ($assignedDoctorId <= 0) {
        respond(200, [
            'success' => true,
            'message' => 'No assigned doctor found for this patient',
            'data' => [
                'hasAssignedDoctor' => false,
                'has_assigned_doctor' => false,
                'conversationId' => null,
                'conversation_id' => null,
                'doctorId' => 0,
                'doctor_id' => 0,
                'doctorName' => '',
                'doctor_name' => '',
                'doctorSpecialty' => '',
                'doctorClinic' => '',
                'patientId' => $patientId,
                'patient_id' => $patientId,
                'patientName' => $patientName,
                'patient_name' => $patientName,
                'patientInitials' => $patientInitials,
                'patientCode' => $patientCode,
                'patient_code' => $patientCode,
                'gestationalAge' => $gestText,
                'dueDateText' => $dueDateText,
                'messages' => [],
                'totalMessages' => 0
            ]
        ]);
    }

    $doctorId = $assignedDoctorId;
} else {
    // Role is doctor
    $doctorId = $userId;
    $patientId = filter_var($_GET['patient_id'] ?? ($_GET['patientId'] ?? 0), FILTER_VALIDATE_INT);
    if (!$patientId || $patientId <= 0) {
        // Automatically default to the most recent patient from conversations
        $recentConvStmt = $pdo->prepare('SELECT patient_id FROM doctor_patient_conversations WHERE doctor_id = ? ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 1');
        $recentConvStmt->execute([$doctorId]);
        $patientId = (int)$recentConvStmt->fetchColumn();

        if ($patientId <= 0) {
            $recentProfStmt = $pdo->prepare('SELECT user_id FROM profiles WHERE assigned_doctor_id = ? LIMIT 1');
            $recentProfStmt->execute([$doctorId]);
            $patientId = (int)$recentProfStmt->fetchColumn();
        }

        if ($patientId <= 0) {
            $patientId = 5; // Default demo patient
        }
    }

    // Fetch patient details
    $patStmt = $pdo->prepare('SELECT u.id, u.name, u.email, p.patient_code, pd.gestational_weeks, pd.gestational_days, pd.estimated_due_date FROM users u LEFT JOIN profiles p ON p.user_id = u.id LEFT JOIN pregnancy_details pd ON pd.user_id = u.id WHERE u.id = ?');
    $patStmt->execute([$patientId]);
    $pat = $patStmt->fetch();

    $patientName = $pat['name'] ?? 'Maya Patel';
    $words = explode(' ', trim($patientName));
    $patientInitials = (count($words) >= 2) ? (strtoupper($words[0][0]) . strtoupper($words[1][0])) : 'MP';
    $patientCode = $pat['patient_code'] ?: ('P-' . (10000 + $patientId));
    $gestText = ($pat['gestational_weeks'] ?? 24) . 'w ' . ($pat['gestational_days'] ?? 3) . 'd';
    $dueDateText = $pat['estimated_due_date'] ? ('Due ' . date('d M Y', strtotime($pat['estimated_due_date']))) : 'Due 13 Feb 2027';
}

// Fetch doctor details from database
$docStmt = $pdo->prepare('SELECT u.id, u.name, u.email, dp.specialty, dp.clinic, dp.phone, p.profile_photo FROM users u LEFT JOIN doctor_profiles dp ON dp.user_id = u.id LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?');
$docStmt->execute([$doctorId]);
$doc = $docStmt->fetch();

$doctorName = $doc['name'] ?? 'Doctor';
$doctorSpecialty = $doc['specialty'] ?? 'Obstetrics & Gynecology';
$doctorClinic = $doc['clinic'] ?? 'Willow Maternity Clinic';

// Ensure conversation record exists
$convId = "conv_d{$doctorId}_p{$patientId}";
$convStmt = $pdo->prepare('SELECT * FROM doctor_patient_conversations WHERE conversation_id = ?');
$convStmt->execute([$convId]);
$conv = $convStmt->fetch();

if (!$conv) {
    $ins = $pdo->prepare('INSERT INTO doctor_patient_conversations (conversation_id, doctor_id, patient_id, title) VALUES (?, ?, ?, ?)');
    $ins->execute([$convId, $doctorId, $patientId, 'Maternity Consultation']);
}

// Mark unread messages sent by the other party as read
if ($role === 'patient') {
    $mark = $pdo->prepare('UPDATE doctor_patient_messages SET is_read = 1, read_at = NOW() WHERE conversation_id = ? AND sender_role = "doctor" AND is_read = 0');
    $mark->execute([$convId]);
    $resetCount = $pdo->prepare('UPDATE doctor_patient_conversations SET patient_unread_count = 0 WHERE conversation_id = ?');
    $resetCount->execute([$convId]);
} else {
    $mark = $pdo->prepare('UPDATE doctor_patient_messages SET is_read = 1, read_at = NOW() WHERE conversation_id = ? AND sender_role = "patient" AND is_read = 0');
    $mark->execute([$convId]);
    $resetCount = $pdo->prepare('UPDATE doctor_patient_conversations SET doctor_unread_count = 0 WHERE conversation_id = ?');
    $resetCount->execute([$convId]);
}

// Fetch all messages in chronological order
$msgStmt = $pdo->prepare('SELECT * FROM doctor_patient_messages WHERE conversation_id = ? ORDER BY created_at ASC, id ASC');
$msgStmt->execute([$convId]);
$msgRows = $msgStmt->fetchAll();

$messages = [];
$scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';

foreach ($msgRows as $m) {
    $isFromMe = ((int)$m['sender_id'] === $userId);
    $senderName = ($m['sender_role'] === 'patient') ? $patientName : $doctorName;

    $attachmentUrl = null;
    if (!empty($m['attachment_path'])) {
        $attachmentUrl = $scheme . '://' . $host . '/momora-AI/messages/download_attachment.php?id=' . $m['id'];
    }

    $epochSec = strtotime($m['created_at']);
    $utcIso = gmdate('Y-m-d\TH:i:s\Z', $epochSec);
    $timeFormatted = gmdate('g:i A', $epochSec);
    $dateFormatted = gmdate('d M Y', $epochSec);

    $messages[] = [
        'id' => (int)$m['id'],
        'conversationId' => $m['conversation_id'],
        'conversation_id' => $m['conversation_id'],
        'senderId' => (int)$m['sender_id'],
        'sender_id' => (int)$m['sender_id'],
        'senderRole' => $m['sender_role'],
        'sender_role' => $m['sender_role'],
        'isFromMe' => $isFromMe,
        'senderName' => $senderName,
        'sender_name' => $senderName,
        'subject' => $m['subject'],
        'messageText' => $m['message_text'],
        'message_text' => $m['message_text'],
        'attachmentPath' => $m['attachment_path'],
        'attachmentName' => $m['attachment_name'],
        'attachment_name' => $m['attachment_name'],
        'attachmentType' => $m['attachment_type'],
        'attachment_type' => $m['attachment_type'],
        'attachmentSize' => $m['attachment_size'] ? (int)$m['attachment_size'] : null,
        'attachment_size' => $m['attachment_size'] ? (int)$m['attachment_size'] : null,
        'attachmentUrl' => $attachmentUrl,
        'attachment_url' => $attachmentUrl,
        'isRead' => (bool)$m['is_read'],
        'is_read' => (bool)$m['is_read'],
        'readAt' => $m['read_at'],
        'read_at' => $m['read_at'],
        'createdAt' => $utcIso,
        'created_at' => $utcIso,
        'timestampMillis' => $epochSec * 1000,
        'timeFormatted' => $timeFormatted,
        'dateFormatted' => $dateFormatted,
        'replyToId' => !empty($m['reply_to_id']) ? (int)$m['reply_to_id'] : null,
        'reply_to_id' => !empty($m['reply_to_id']) ? (int)$m['reply_to_id'] : null,
        'replyToText' => $m['reply_to_text'] ?? null,
        'reply_to_text' => $m['reply_to_text'] ?? null,
        'replyToSender' => $m['reply_to_sender'] ?? null,
        'reply_to_sender' => $m['reply_to_sender'] ?? null
    ];
}

respond(200, [
    'success' => true,
    'data' => [
        'hasAssignedDoctor' => true,
        'has_assigned_doctor' => true,
        'conversationId' => $convId,
        'conversation_id' => $convId,
        'doctorId' => $doctorId,
        'doctor_id' => $doctorId,
        'doctorName' => $doctorName,
        'doctor_name' => $doctorName,
        'doctorSpecialty' => $doctorSpecialty,
        'doctorClinic' => $doctorClinic,
        'patientId' => $patientId,
        'patient_id' => $patientId,
        'patientName' => $patientName,
        'patient_name' => $patientName,
        'patientInitials' => $patientInitials,
        'patientCode' => $patientCode,
        'patient_code' => $patientCode,
        'gestationalAge' => $gestText,
        'dueDateText' => $dueDateText,
        'messages' => $messages,
        'totalMessages' => count($messages)
    ]
]);
