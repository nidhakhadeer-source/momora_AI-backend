<?php
// =============================================================================
// Momora AI - Send Message Endpoint (POST)
// Endpoint: /messages/send.php
// Supports multipart/form-data for attachments (PDF, JPG, PNG, and Audio M4A/AAC up to 10MB)
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = authenticateUser($pdo, ['patient', 'doctor']);
$role = $user['role'];
$userId = (int)$user['id'];

// Determine doctorId and patientId based on sender role
if ($role === 'patient') {
    $patientId = $userId;

    // 1. Get assigned doctor from profile
    $profStmt = $pdo->prepare('SELECT assigned_doctor_id FROM profiles WHERE user_id = ?');
    $profStmt->execute([$patientId]);
    $assignedDoctorId = (int)$profStmt->fetchColumn();

    // 2. If not set, check appointments
    if ($assignedDoctorId <= 0) {
        $apptStmt = $pdo->prepare('SELECT doctor_id FROM appointments WHERE patient_id = ? AND doctor_id IS NOT NULL AND doctor_id > 0 ORDER BY appointment_date DESC, id DESC LIMIT 1');
        $apptStmt->execute([$patientId]);
        $assignedDoctorId = (int)$apptStmt->fetchColumn();
        if ($assignedDoctorId > 0) {
            $upd = $pdo->prepare('UPDATE profiles SET assigned_doctor_id = ? WHERE user_id = ? AND (assigned_doctor_id IS NULL OR assigned_doctor_id = 0)');
            $upd->execute([$assignedDoctorId, $patientId]);
        }
    }

    if ($assignedDoctorId <= 0) {
        respond(400, [
            'success' => false,
            'message' => 'No maternity doctor is currently assigned to your account. Please contact your clinic to be connected with your doctor.'
        ]);
    }

    $reqDoctorId = filter_var($_POST['doctor_id'] ?? ($_POST['doctorId'] ?? $assignedDoctorId), FILTER_VALIDATE_INT);
    $doctorId = ($reqDoctorId && $reqDoctorId > 0) ? $reqDoctorId : $assignedDoctorId;

    if (!isDoctorAssignedToPatient($pdo, $doctorId, $patientId) && $doctorId !== $assignedDoctorId) {
        respond(403, [
            'success' => false,
            'message' => 'Unauthorized: You can only message your assigned doctor'
        ]);
    }
} else {
    // Role is doctor
    $doctorId = $userId;
    $patientId = filter_var($_POST['patient_id'] ?? ($_POST['patientId'] ?? 0), FILTER_VALIDATE_INT);
    if (!$patientId || $patientId <= 0) {
        $recentConv = $pdo->prepare('SELECT patient_id FROM doctor_patient_conversations WHERE doctor_id = ? ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 1');
        $recentConv->execute([$doctorId]);
        $patientId = (int)$recentConv->fetchColumn();
    }
    if (!$patientId || $patientId <= 0) {
        $recentProf = $pdo->prepare('SELECT user_id FROM profiles WHERE assigned_doctor_id = ? LIMIT 1');
        $recentProf->execute([$doctorId]);
        $patientId = (int)$recentProf->fetchColumn();
    }
    if (!$patientId || $patientId <= 0) {
        $patientId = 5; // Default demo patient
    }
}

$messageText = trim($_POST['message_text'] ?? ($_POST['message'] ?? ($_POST['advice_text'] ?? '')));
$subject = trim($_POST['subject'] ?? '');
$replyToId = filter_var($_POST['reply_to_id'] ?? ($_POST['replyToId'] ?? null), FILTER_VALIDATE_INT) ?: null;
$replyToText = trim($_POST['reply_to_text'] ?? ($_POST['replyToText'] ?? '')) ?: null;
$replyToSender = trim($_POST['reply_to_sender'] ?? ($_POST['replyToSender'] ?? '')) ?: null;
$saveCopy = isset($_POST['save_copy']) ? ($_POST['save_copy'] == '1' || $_POST['save_copy'] == 'true' ? 1 : 0) : (isset($_POST['saveCopy']) ? ($_POST['saveCopy'] == '1' || $_POST['saveCopy'] == 'true' ? 1 : 0) : 1);

if ($replyToId && (empty($replyToText) || empty($replyToSender))) {
    $refStmt = $pdo->prepare('SELECT sender_role, message_text FROM doctor_patient_messages WHERE id = ?');
    $refStmt->execute([$replyToId]);
    $refRow = $refStmt->fetch();
    if ($refRow) {
        if (empty($replyToText)) {
            $replyToText = mb_substr($refRow['message_text'], 0, 160);
        }
        if (empty($replyToSender)) {
            $replyToSender = ($refRow['sender_role'] === 'patient') ? 'Patient' : 'Doctor';
        }
    }
}

// Handle optional file attachment (PDF, Images, or Voice Recording Audio)
$attachmentFile = $_FILES['file'] ?? ($_FILES['attachment'] ?? null);

$attachmentPath = null;
$attachmentName = null;
$attachmentType = null;
$attachmentSize = null;
$attachmentMime = null;

if ($attachmentFile && !empty($attachmentFile['name']) && $attachmentFile['error'] !== UPLOAD_ERR_NO_FILE) {
    if ($attachmentFile['error'] !== UPLOAD_ERR_OK) {
        respond(400, [
            'success' => false,
            'message' => 'Attachment upload failed with code: ' . $attachmentFile['error']
        ]);
    }

    $maxBytes = 10 * 1024 * 1024; // 10MB
    if ($attachmentFile['size'] > $maxBytes) {
        respond(400, [
            'success' => false,
            'message' => 'File size exceeds 10MB limit'
        ]);
    }

    $origName = basename($attachmentFile['name']);
    $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    $allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'm4a', 'aac', 'mp4', 'wav', '3gp', 'mp3'];
    if (!in_array($origExt, $allowedExts, true)) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid file extension. Allowed formats: PDF, JPG, PNG, M4A, AAC, WAV'
        ]);
    }

    // MIME check via finfo
    $tmpPath = $attachmentFile['tmp_name'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = finfo_file($finfo, $tmpPath);
    finfo_close($finfo);

    $allowedMimes = [
        'application/pdf',
        'image/jpeg',
        'image/pjpeg',
        'image/png',
        'audio/mp4',
        'audio/m4a',
        'audio/x-m4a',
        'audio/aac',
        'audio/3gpp',
        'audio/wav',
        'audio/x-wav',
        'audio/mpeg',
        'video/mp4',
        'video/3gpp',
        'application/octet-stream'
    ];

    if (!in_array($detectedMime, $allowedMimes, true)) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid file type: ' . htmlspecialchars($detectedMime)
        ]);
    }

    // Magic bytes validation
    $handle = fopen($tmpPath, 'rb');
    $headerBytes = fread($handle, 32);
    fclose($handle);

    $isValidMagic = false;
    $canonicalType = 'image';

    if ($origExt === 'pdf') {
        if (strpos($headerBytes, '%PDF') === 0) {
            $isValidMagic = true;
            $canonicalType = 'pdf';
        }
    } elseif ($origExt === 'jpg' || $origExt === 'jpeg') {
        if (substr($headerBytes, 0, 3) === "\xFF\xD8\xFF") {
            $isValidMagic = true;
            $canonicalType = 'image';
        }
    } elseif ($origExt === 'png') {
        if (substr($headerBytes, 0, 8) === "\x89PNG\r\n\x1a\n") {
            $isValidMagic = true;
            $canonicalType = 'image';
        }
    } elseif (in_array($origExt, ['m4a', 'aac', 'mp4', 'wav', '3gp', 'mp3'], true)) {
        // Audio formats:
        // 1. MP4 / M4A / 3GP ftyp box
        if (strpos($headerBytes, 'ftyp') !== false) {
            $isValidMagic = true;
            $canonicalType = 'audio';
            if ($detectedMime === 'application/octet-stream' || strpos($detectedMime, 'video') !== false) {
                $detectedMime = 'audio/mp4';
            }
        }
        // 2. ADTS AAC sync word
        elseif (strlen($headerBytes) >= 2 && ord($headerBytes[0]) === 0xFF && (ord($headerBytes[1]) & 0xF0) === 0xF0) {
            $isValidMagic = true;
            $canonicalType = 'audio';
            $detectedMime = 'audio/aac';
        }
        // 3. RIFF WAVE
        elseif (strpos($headerBytes, 'RIFF') === 0 && strpos($headerBytes, 'WAVE') === 8) {
            $isValidMagic = true;
            $canonicalType = 'audio';
            $detectedMime = 'audio/wav';
        }
        // 4. MP3 ID3 or frame sync
        elseif (strpos($headerBytes, 'ID3') === 0 || (strlen($headerBytes) >= 2 && ord($headerBytes[0]) === 0xFF && (ord($headerBytes[1]) & 0xE0) === 0xE0)) {
            $isValidMagic = true;
            $canonicalType = 'audio';
            $detectedMime = 'audio/mpeg';
        }
    }

    if (!$isValidMagic) {
        respond(400, [
            'success' => false,
            'message' => 'File content does not match expected format'
        ]);
    }

    // Store in uploads/attachments
    $safeExt = ($origExt === 'jpeg') ? 'jpg' : $origExt;
    $safeName = 'att_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $safeExt;
    
    $localUploadDir = __DIR__ . '/../uploads/attachments/';
    $htdocsUploadDir = 'C:/xamp/htdocs/momora-AI/uploads/attachments/';

    if (!is_dir($localUploadDir)) {
        @mkdir($localUploadDir, 0755, true);
    }
    if (!is_dir($htdocsUploadDir)) {
        @mkdir($htdocsUploadDir, 0755, true);
    }

    $destLocal = $localUploadDir . $safeName;
    $saved = false;
    if (is_uploaded_file($tmpPath)) {
        $saved = move_uploaded_file($tmpPath, $destLocal);
    } else {
        $saved = copy($tmpPath, $destLocal);
    }

    if (!$saved) {
        respond(500, [
            'success' => false,
            'message' => 'Failed to save attachment securely'
        ]);
    }

    // Mirror to htdocs if different path
    $destHtdocs = $htdocsUploadDir . $safeName;
    if ($destLocal !== $destHtdocs && file_exists($destLocal)) {
        @copy($destLocal, $destHtdocs);
    }

    $attachmentPath = 'uploads/attachments/' . $safeName;
    $attachmentName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $origName);
    $attachmentType = $canonicalType;
    $attachmentSize = (int)$attachmentFile['size'];
    $attachmentMime = $detectedMime;
}

if (empty($messageText) && empty($attachmentPath)) {
    respond(400, [
        'success' => false,
        'message' => 'Message text or attachment is required'
    ]);
}

$convId = "conv_d{$doctorId}_p{$patientId}";

// Ensure conversation exists
$checkConv = $pdo->prepare('SELECT id FROM doctor_patient_conversations WHERE conversation_id = ?');
$checkConv->execute([$convId]);
if (!$checkConv->fetch()) {
    $insConv = $pdo->prepare('INSERT INTO doctor_patient_conversations (conversation_id, doctor_id, patient_id, title) VALUES (?, ?, ?, ?)');
    $insConv->execute([$convId, $doctorId, $patientId, 'Maternity Consultation']);
}

// Insert message
$insertSql = 'INSERT INTO doctor_patient_messages 
    (conversation_id, doctor_id, patient_id, sender_id, sender_role, subject, message_text, attachment_path, attachment_name, attachment_type, attachment_size, attachment_mime, is_read, created_at, reply_to_id, reply_to_text, reply_to_sender)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), ?, ?, ?)';

$insStmt = $pdo->prepare($insertSql);
$insStmt->execute([
    $convId,
    $doctorId,
    $patientId,
    $userId,
    $role,
    $subject ?: null,
    $messageText,
    $attachmentPath,
    $attachmentName,
    $attachmentType,
    $attachmentSize,
    $attachmentMime,
    $replyToId,
    $replyToText,
    $replyToSender
]);
$messageId = (int)$pdo->lastInsertId();

// Update conversation summary
$lastSnippet = $messageText;
if (empty($lastSnippet) && $attachmentName) {
    if ($attachmentType === 'audio') {
        $lastSnippet = "Voice message: $attachmentName";
    } elseif ($attachmentType === 'pdf') {
        $lastSnippet = "Attached report: $attachmentName";
    } else {
        $lastSnippet = "Attached image: $attachmentName";
    }
}

if ($role === 'patient') {
    $updConv = $pdo->prepare('UPDATE doctor_patient_conversations SET last_message = ?, last_message_at = NOW(), doctor_unread_count = doctor_unread_count + 1 WHERE conversation_id = ?');
    $updConv->execute([$lastSnippet, $convId]);
} else {
    $updConv = $pdo->prepare('UPDATE doctor_patient_conversations SET last_message = ?, last_message_at = NOW(), patient_unread_count = patient_unread_count + 1 WHERE conversation_id = ?');
    $updConv->execute([$lastSnippet, $convId]);

    // Save copy in doctor_advice consultation record table if requested
    if ($saveCopy) {
        try {
            $advStmt = $pdo->prepare('INSERT INTO doctor_advice (doctor_id, patient_id, subject, advice_text, save_copy, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
            $advStmt->execute([$doctorId, $patientId, $subject ?: 'Clinical Follow-up', $messageText, $saveCopy]);
        } catch (\Throwable $e) {
            // Non-critical if table differs
        }
    }
}

// Notification & FCM (triggered strictly after successful message insert)
if ($messageId > 0) {
    require_once __DIR__ . '/../notifications/fcm_service.php';

    $senderName = trim($user['name'] ?? '') ?: ($role === 'patient' ? 'Patient' : 'Doctor');
    $previewBase = trim($subject ? "$subject: $lastSnippet" : $lastSnippet);
    if ($previewBase === '') {
        $previewBase = 'New consultation message';
    }
    $shortPreview = (mb_strlen($previewBase) > 120)
        ? (mb_substr($previewBase, 0, 117) . '...')
        : $previewBase;

    if ($role === 'patient' && $doctorId > 0 && $doctorId !== $userId) {
        // Verify assigned doctor recipient user record and role
        $recStmt = $pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id = ?');
        $recStmt->execute([$doctorId]);
        $recipient = $recStmt->fetch();

        if ($recipient && strtolower($recipient['role']) === 'doctor' && (int)$recipient['is_active'] === 1) {
            $notifTitle = "Message from $senderName";
            $notifSubtitle = $shortPreview;
            $notifDetail = "Tap to view consultation from $senderName";

            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (
                    user_id, title, subtitle, detail_text, type, is_new, is_read,
                    target_screen, related_patient_id, related_patient_name, related_doctor_id, related_message_id
                 ) VALUES (?, ?, ?, ?, "REPORT_REVIEW", 1, 0, ?, ?, ?, ?, ?)'
            );
            $notifStmt->execute([
                $doctorId,
                $notifTitle,
                $notifSubtitle,
                $notifDetail,
                'doctor_advice',
                $patientId,
                $senderName,
                $doctorId,
                $messageId
            ]);
            $notifId = (int)$pdo->lastInsertId();

            try {
                $extraData = [
                    'sender_id'          => (string)$userId,
                    'expected_role'      => 'doctor',
                    'patient_id'         => (string)$patientId,
                    'patient_name'       => (string)$senderName,
                    'doctor_id'          => (string)$doctorId,
                    'message_id'         => (string)$messageId,
                    'extra_patient_id'   => (string)$patientId,
                    'extra_patient_name' => (string)$senderName
                ];
                sendFcmNotificationToUser($pdo, $doctorId, $notifTitle, $notifSubtitle, $notifDetail, 'PATIENT_MESSAGE', $notifId, 'doctor_advice', $extraData);
            } catch (\Throwable $e) {
                error_log("FCM error: " . $e->getMessage());
            }
        }
    } elseif ($role === 'doctor' && $patientId > 0 && $patientId !== $userId) {
        // Verify patient recipient user record and role
        $recStmt = $pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id = ?');
        $recStmt->execute([$patientId]);
        $recipient = $recStmt->fetch();

        if ($recipient && strtolower($recipient['role']) === 'patient' && (int)$recipient['is_active'] === 1) {
            $docDisplayName = (stripos($senderName, 'dr') === 0) ? $senderName : "Dr. $senderName";
            $notifTitle = "Reply from $docDisplayName";
            $notifSubtitle = $shortPreview;
            $notifDetail = "Tap to open Contact My Doctor";

            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (
                    user_id, title, subtitle, detail_text, type, is_new, is_read,
                    target_screen, related_patient_id, related_doctor_id, related_doctor_name, related_message_id
                 ) VALUES (?, ?, ?, ?, "REPORT_REVIEW", 1, 0, ?, ?, ?, ?, ?)'
            );
            $notifStmt->execute([
                $patientId,
                $notifTitle,
                $notifSubtitle,
                $notifDetail,
                'contact_doctor',
                $patientId,
                $doctorId,
                $docDisplayName,
                $messageId
            ]);
            $notifId = (int)$pdo->lastInsertId();

            try {
                $extraData = [
                    'sender_id'     => (string)$userId,
                    'expected_role' => 'patient',
                    'doctor_id'     => (string)$doctorId,
                    'doctor_name'   => (string)$docDisplayName,
                    'patient_id'    => (string)$patientId,
                    'message_id'    => (string)$messageId
                ];
                sendFcmNotificationToUser($pdo, $patientId, $notifTitle, $notifSubtitle, $notifDetail, 'DOCTOR_MESSAGE', $notifId, 'contact_doctor', $extraData);
            } catch (\Throwable $e) {
                error_log("FCM error: " . $e->getMessage());
            }
        }
    }
}

// Fetch created message item
$fetchStmt = $pdo->prepare('SELECT * FROM doctor_patient_messages WHERE id = ?');
$fetchStmt->execute([$messageId]);
$m = $fetchStmt->fetch();

$scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$attachmentUrl = !empty($m['attachment_path']) ? ($scheme . '://' . $host . '/momora-AI/messages/download_attachment.php?id=' . $m['id']) : null;

respond(201, [
    'success' => true,
    'message' => 'Message sent successfully',
    'data' => [
        'id' => (int)$m['id'],
        'conversationId' => $m['conversation_id'],
        'conversation_id' => $m['conversation_id'],
        'senderId' => (int)$m['sender_id'],
        'sender_id' => (int)$m['sender_id'],
        'senderRole' => $m['sender_role'],
        'sender_role' => $m['sender_role'],
        'isFromMe' => true,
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
        'isRead' => false,
        'is_read' => false,
        'readAt' => null,
        'read_at' => null,
        'createdAt' => gmdate('Y-m-d\TH:i:s\Z', strtotime($m['created_at'])),
        'created_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($m['created_at'])),
        'timestampMillis' => strtotime($m['created_at']) * 1000,
        'timeFormatted' => gmdate('g:i A', strtotime($m['created_at'])),
        'dateFormatted' => gmdate('d M Y', strtotime($m['created_at'])),
        'replyToId' => !empty($m['reply_to_id']) ? (int)$m['reply_to_id'] : null,
        'reply_to_id' => !empty($m['reply_to_id']) ? (int)$m['reply_to_id'] : null,
        'replyToText' => $m['reply_to_text'] ?? null,
        'reply_to_text' => $m['reply_to_text'] ?? null,
        'replyToSender' => $m['reply_to_sender'] ?? null,
        'reply_to_sender' => $m['reply_to_sender'] ?? null
    ]
]);
