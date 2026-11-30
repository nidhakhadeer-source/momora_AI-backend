<?php
// =============================================================================
// Momora AI - Fetch Patient Profile Endpoint
// =============================================================================

require_once __DIR__ . '/../config/config.php';

$user = authenticateUser($pdo);
$userId = (int)$user['id'];

// If a doctor or admin is requesting a specific patient profile
if (($user['role'] === 'doctor' || $user['role'] === 'admin') && !empty($_GET['user_id'])) {
    $reqId = filter_var($_GET['user_id'], FILTER_VALIDATE_INT);
    if ($reqId && $reqId > 0) {
        $userId = $reqId;
    }
}

$stmt = $pdo->prepare(
    'SELECT
        u.id AS user_id,
        u.name AS full_name,
        u.email,
        p.patient_code,
        p.phone,
        p.date_of_birth,
        p.blood_group,
        p.gender,
        p.address,
        p.profile_photo,
        p.is_care_team_sharing_on,
        p.reminder_summary,
        d.name AS care_team_doctor_name
     FROM users u
     LEFT JOIN profiles p ON p.user_id = u.id
     LEFT JOIN users d ON d.id = p.assigned_doctor_id
     WHERE u.id = ?'
);
$stmt->execute([$userId]);
$profile = $stmt->fetch();

if (!$profile) {
    respond(404, ['success' => false, 'message' => 'Profile not found']);
}

// Generate initials (e.g. Maya Patel -> MP)
$words = explode(' ', trim($profile['full_name']));
$initials = '';
foreach ($words as $w) {
    if (!empty($w)) {
        $initials .= strtoupper($w[0]);
    }
}
$avatarInitials = substr($initials, 0, 2) ?: 'PT';

// Generate full public URL for profile photo if uploaded
$photoUrl = null;
if (!empty($profile['profile_photo'])) {
    $photoPath = $profile['profile_photo'];
    if (preg_match('#^https?://(?:localhost|127\.0\.0\.1)(?::\d+)?(?:/.*)?/(uploads/.+)$#i', $photoPath, $m)) {
        $photoPath = $m[1];
    }
    if (preg_match('/^https?:\/\//i', $photoPath)) {
        $photoUrl = $photoPath;
    } else {
        $proto = !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
            ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])
            : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');

        $host = !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
            ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0])
            : ($_SERVER['HTTP_HOST'] ?? 'localhost');

        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $scriptDir = dirname($scriptName);
        $appBaseDir = dirname($scriptDir);
        if ($appBaseDir === '/' || $appBaseDir === '\\' || $appBaseDir === '.') {
            $appBaseDir = '';
        }

        $cleanPath = ltrim(str_replace('\\', '/', $photoPath), '/');
        if (strpos($cleanPath, 'momora-AI/') === 0) {
            $cleanPath = substr($cleanPath, strlen('momora-AI/'));
        }

        $photoUrl = $proto . '://' . $host . $appBaseDir . '/' . $cleanPath;
    }
}

// Format date of birth nicely if set
$dobFormatted = $profile['date_of_birth'] ?? '';
if (!empty($profile['date_of_birth'])) {
    $dobFormatted = date('d M Y', strtotime($profile['date_of_birth']));
}

$patientCode = $profile['patient_code'] ?: ('P-' . (10000 + $userId));
$doctorName = $profile['care_team_doctor_name'] ?: 'Dr Amelia Chen';

respond(200, [
    'success' => true,
    'data' => [
        'avatarInitials' => $avatarInitials,
        'profilePhoto' => $profile['profile_photo'] ?? null,
        'photoUrl' => $photoUrl,
        'patientName' => $profile['full_name'],
        'patientId' => $patientCode,
        'fullName' => $profile['full_name'],
        'email' => $profile['email'],
        'phone' => $profile['phone'] ?? null,
        'dateOfBirth' => $dobFormatted,
        'gender' => $profile['gender'] ?? null,
        'bloodGroup' => $profile['blood_group'] ?: 'O positive',
        'address' => $profile['address'] ?? null,
        'isCareTeamSharingOn' => (bool)($profile['is_care_team_sharing_on'] ?? true),
        'careTeamDoctorName' => $doctorName,
        'reminderSummary' => $profile['reminder_summary'] ?: 'Medication and appointment alerts'
    ]
]);
