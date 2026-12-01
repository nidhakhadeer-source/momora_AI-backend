<?php
// =============================================================================
// Momora AI - Fetch Notifications Endpoint
// Endpoint: /notifications/notification_fetch.php
// Method: GET or POST
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$input = getInput();

// 1. Require strict server-side token authentication (never trust client-supplied user_id)
$bearerToken = getBearerToken();
if (empty($bearerToken)) {
    respond(401, [
        'success' => false,
        'message' => 'Unauthorized: Authentication token is required'
    ]);
}

$authUser = authenticateUser($pdo);
$authUserId = (int)$authUser['id'];
$authRole = strtolower(trim((string)$authUser['role']));

// 2. Determine target user_id and enforce role-based access control
$requestedUserIdRaw = $input['user_id'] ?? ($_GET['user_id'] ?? ($_POST['user_id'] ?? null));
$userId = $authUserId;

if ($requestedUserIdRaw !== null && trim((string)$requestedUserIdRaw) !== '') {
    $requestedUserId = filter_var($requestedUserIdRaw, FILTER_VALIDATE_INT);
    if ($requestedUserId === false || $requestedUserId <= 0) {
        respond(400, [
            'success' => false,
            'message' => 'Valid user_id is required'
        ]);
    }

    if ($requestedUserId !== $authUserId) {
        if ($authRole !== 'admin') {
            respond(403, [
                'success' => false,
                'message' => 'Forbidden: You are not authorized to access another user\'s notifications'
            ]);
        }
        $userId = $requestedUserId;
    }
}

try {
    // 2. Confirm user exists
    $uStmt = $pdo->prepare('SELECT id, name, role, is_active FROM users WHERE id = ?');
    $uStmt->execute([$userId]);
    $user = $uStmt->fetch();

    if (!$user) {
        respond(404, [
            'success' => false,
            'message' => 'User not found'
        ]);
    }

    if ((int)$user['is_active'] !== 1) {
        respond(403, [
            'success' => false,
            'message' => 'Account access has been deactivated by administrator'
        ]);
    }

    // 2b. Opportunistically dispatch upcoming appointment reminders for this user (deduplicated)
    $targetUserRole = strtolower(trim((string)($user['role'] ?? '')));
    if ($targetUserRole === 'patient' || $targetUserRole === 'doctor') {
        try {
            require_once __DIR__ . '/../appointments/appointment_notifications.php';
            dispatchUpcomingAppointmentReminders($pdo, $userId, $targetUserRole);
        } catch (\Throwable $e) {
            error_log('Notification fetch upcoming appointment check failed: ' . $e->getMessage());
        }
    }

    // 3. Calculate total and unread counts for this user
    $countStmt = $pdo->prepare('SELECT COUNT(*) AS total_count FROM notifications WHERE user_id = ?');
    $countStmt->execute([$userId]);
    $totalCount = (int)$countStmt->fetchColumn();

    $unreadStmt = $pdo->prepare('SELECT COUNT(*) AS unread_count FROM notifications WHERE user_id = ? AND is_read = 0');
    $unreadStmt->execute([$userId]);
    $unreadCount = (int)$unreadStmt->fetchColumn();

    // 4. Check if unread filter requested
    $unreadOnlyRaw = $input['unread_only'] ?? ($_GET['unread_only'] ?? null);
    $statusRaw = strtolower(trim((string)($input['status'] ?? ($_GET['status'] ?? ''))));
    $unreadOnly = ($unreadOnlyRaw === '1' || $unreadOnlyRaw === 'true' || $unreadOnlyRaw === true || $statusRaw === 'unread');

    $limit = isset($input['limit']) ? min(max((int)$input['limit'], 1), 100) : 50;

    $sql = 'SELECT id, user_id, title, subtitle, detail_text, type, is_new, is_read, created_at,
                   target_screen, related_patient_id, related_patient_name,
                   related_doctor_id, related_doctor_name, related_message_id
            FROM notifications
            WHERE user_id = ?';

    if ($unreadOnly) {
        $sql .= ' AND is_read = 0';
    }

    $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $items = [];
    $validTypes = ['APPOINTMENT', 'REMINDER', 'REPORT_REVIEW', 'WEEKLY_DISCOVERY'];
    foreach ($rows as $n) {
        $rawType = strtoupper(trim((string)($n['type'] ?? '')));
        $safeType = in_array($rawType, $validTypes, true) ? $rawType : 'REMINDER';
        $createdIso = !empty($n['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($n['created_at'])) : null;

        $items[] = [
            'id' => (string)$n['id'],
            'user_id' => (int)$n['user_id'],
            'title' => (string)($n['title'] ?? ''),
            'subtitle' => (string)($n['subtitle'] ?? ''),
            'detail_text' => (string)($n['detail_text'] ?? ''),
            'detailText' => (string)($n['detail_text'] ?? ''),
            'type' => $safeType,
            'is_new' => (bool)$n['is_new'],
            'isNew' => (bool)$n['is_new'],
            'is_read' => (bool)$n['is_read'],
            'isRead' => (bool)$n['is_read'],
            'created_at' => $createdIso ?? $n['created_at'],
            'target_screen' => $n['target_screen'] ?? null,
            'targetScreen' => $n['target_screen'] ?? null,
            'related_patient_id' => $n['related_patient_id'] !== null ? (string)$n['related_patient_id'] : null,
            'patient_id' => $n['related_patient_id'] !== null ? (string)$n['related_patient_id'] : null,
            'patientId' => $n['related_patient_id'] !== null ? (string)$n['related_patient_id'] : null,
            'related_patient_name' => $n['related_patient_name'] ?? null,
            'patient_name' => $n['related_patient_name'] ?? null,
            'patientName' => $n['related_patient_name'] ?? null,
            'related_doctor_id' => $n['related_doctor_id'] !== null ? (string)$n['related_doctor_id'] : null,
            'doctor_id' => $n['related_doctor_id'] !== null ? (string)$n['related_doctor_id'] : null,
            'doctorId' => $n['related_doctor_id'] !== null ? (string)$n['related_doctor_id'] : null,
            'related_doctor_name' => $n['related_doctor_name'] ?? null,
            'doctor_name' => $n['related_doctor_name'] ?? null,
            'doctorName' => $n['related_doctor_name'] ?? null,
            'related_message_id' => $n['related_message_id'] !== null ? (string)$n['related_message_id'] : null,
            'message_id' => $n['related_message_id'] !== null ? (string)$n['related_message_id'] : null
        ];
    }

    respond(200, [
        'success' => true,
        'user_id' => $userId,
        'total_count' => $totalCount,
        'unread_count' => $unreadCount,
        'returned_count' => count($items),
        'unread_only' => $unreadOnly,
        'data' => $items
    ]);

} catch (PDOException $e) {
    respond(500, [
        'success' => false,
        'message' => 'Database operation failed: ' . $e->getMessage()
    ]);
}
