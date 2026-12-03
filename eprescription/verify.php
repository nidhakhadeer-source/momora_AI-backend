
<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'POST method required'
    ]);
}

// Prototype: pharmacist submits the verification code
$verificationCode = strtoupper(trim(
    $_POST['verification_code'] ?? ''
));

if ($verificationCode === '') {
    respond(400, [
        'success' => false,
        'message' => 'Verification code is required'
    ]);
}

$codeHash = hash('sha256', $verificationCode);

$stmt = $pdo->prepare(
    "SELECT prescription_id, doctor_name, hospital_name,
            diagnosis_note, doctor_instructions, expires_at
     FROM e_prescriptions
     WHERE prescription_code_hash = ?
       AND status = 'issued'
       AND expires_at > UTC_TIMESTAMP()
     LIMIT 1"
);

$stmt->execute([$codeHash]);
$prescription = $stmt->fetch();

if (!$prescription) {
    respond(404, [
        'success' => false,
        'message' => 'Invalid, expired, cancelled, or already dispensed code'
    ]);
}

$itemStmt = $pdo->prepare(
    "SELECT medicine_name, strength, dosage, frequency,
            duration, quantity, instructions
     FROM e_prescription_items
     WHERE prescription_id = ?"
);

$itemStmt->execute([
    (int)$prescription['prescription_id']
]);

$medicines = $itemStmt->fetchAll();

respond(200, [
    'success' => true,
    'message' => 'Prescription verified',
    'doctor_name' => $prescription['doctor_name'],
    'hospital_name' => $prescription['hospital_name'],
    'diagnosis_note' => $prescription['diagnosis_note'],
    'doctor_instructions' => $prescription['doctor_instructions'],
    'expires_at' => $prescription['expires_at'],
    'medicines' => $medicines
]);
