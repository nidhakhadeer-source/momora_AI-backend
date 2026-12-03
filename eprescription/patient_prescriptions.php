<?php
// =============================================================================
// Momora AI - Patient E-Prescriptions Fetch Endpoint (GET)
// Returns prescriptions strictly belonging to the authenticated patient user.
// Never trusts a client-supplied patient ID and never exposes code hashes.
// =============================================================================

require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, [
        'success' => false,
        'message' => 'GET method required'
    ]);
}

$patient = require_auth('patient');
$patientId = (int)$patient['id'];

// Reject attempts to query another patient's prescriptions via query params
$requestedPatientId = filter_var(
    $_GET['patient_user_id'] ?? ($_GET['patient_id'] ?? ($_GET['user_id'] ?? null)),
    FILTER_VALIDATE_INT
);
if ($requestedPatientId !== false && $requestedPatientId !== null && (int)$requestedPatientId !== $patientId) {
    respond(403, [
        'success' => false,
        'message' => 'Forbidden: You can only view your own prescriptions'
    ]);
}

$stmt = $pdo->prepare(
    "SELECT
        prescription_id,
        doctor_user_id,
        patient_user_id,
        doctor_name,
        hospital_name,
        diagnosis_note,
        doctor_instructions,
        CASE
            WHEN status = 'issued' AND expires_at <= UTC_TIMESTAMP() THEN 'expired'
            ELSE status
        END AS effective_status,
        expires_at,
        dispensed_at,
        pharmacy_name,
        pharmacist_name,
        UNIX_TIMESTAMP(created_at) AS created_at_epoch
     FROM e_prescriptions
     WHERE patient_user_id = ?
     ORDER BY created_at DESC, prescription_id DESC"
);
$stmt->execute([$patientId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$itemsByPrescription = [];
if (!empty($rows)) {
    $ids = array_map(fn($r) => (int)$r['prescription_id'], $rows);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $itemStmt = $pdo->prepare(
        "SELECT
            item_id,
            prescription_id,
            medicine_name,
            strength,
            dosage,
            frequency,
            duration,
            quantity,
            instructions
         FROM e_prescription_items
         WHERE prescription_id IN ($placeholders)
         ORDER BY item_id ASC"
    );
    $itemStmt->execute($ids);
    $itemRows = $itemStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($itemRows as $item) {
        $pId = (int)$item['prescription_id'];
        $itemsByPrescription[$pId][] = [
            'item_id' => (int)$item['item_id'],
            'medicine_name' => (string)$item['medicine_name'],
            'strength' => (string)($item['strength'] ?? ''),
            'dosage' => (string)$item['dosage'],
            'frequency' => (string)$item['frequency'],
            'duration' => (string)$item['duration'],
            'quantity' => (string)($item['quantity'] ?? ''),
            'instructions' => (string)($item['instructions'] ?? '')
        ];
    }
}

$prescriptions = [];
foreach ($rows as $row) {
    $pId = (int)$row['prescription_id'];
    $expiresIso = !empty($row['expires_at'])
        ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['expires_at'] . ' UTC'))
        : null;
    $dispensedIso = !empty($row['dispensed_at'])
        ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['dispensed_at'] . ' UTC'))
        : null;
    $createdIso = !empty($row['created_at_epoch'])
        ? gmdate('Y-m-d\TH:i:s\Z', (int)$row['created_at_epoch'])
        : null;

    $prescriptions[] = [
        'prescription_id' => $pId,
        'doctor_user_id' => (int)$row['doctor_user_id'],
        'patient_user_id' => (int)$row['patient_user_id'],
        'doctor_name' => (string)$row['doctor_name'],
        'hospital_name' => (string)$row['hospital_name'],
        'diagnosis_note' => (string)($row['diagnosis_note'] ?? ''),
        'doctor_instructions' => (string)($row['doctor_instructions'] ?? ''),
        'status' => (string)$row['effective_status'],
        'verification_code' => null, // Issuance-only; never reconstructed from SHA-256 hash
        'expires_at' => $expiresIso,
        'dispensed_at' => $dispensedIso,
        'pharmacy_name' => $row['pharmacy_name'] !== null ? (string)$row['pharmacy_name'] : null,
        'pharmacist_name' => $row['pharmacist_name'] !== null ? (string)$row['pharmacist_name'] : null,
        'created_at' => $createdIso,
        'medicines' => $itemsByPrescription[$pId] ?? []
    ];
}

respond(200, [
    'success' => true,
    'message' => 'E-prescriptions retrieved successfully',
    'data' => $prescriptions
]);
