
<?php
require_once __DIR__ . '/../config/config.php';

$doctor = require_auth('doctor');
$input = getInput();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'POST method required'
    ]);
}

$patientId = (int)($input['patient_user_id'] ?? 0);
$items = $input['medicines'] ?? [];

if ($patientId <= 0 || !is_array($items) || count($items) < 1) {
    respond(400, [
        'success' => false,
        'message' => 'Patient and medicine details are required'
    ]);
}

if (!isDoctorAssignedToPatient(
    $pdo,
    (int)$doctor['id'],
    $patientId
)) {
    respond(403, [
        'success' => false,
        'message' => 'You are not assigned to this patient'
    ]);
}

$patientStmt = $pdo->prepare(
    "SELECT id FROM users
     WHERE id = ? AND role = 'patient' AND is_active = 1
     LIMIT 1"
);
$patientStmt->execute([$patientId]);

if (!$patientStmt->fetch()) {
    respond(404, [
        'success' => false,
        'message' => 'Patient account not found'
    ]);
}

$doctorStmt = $pdo->prepare(
    'SELECT clinic FROM doctor_profiles
     WHERE user_id = ? LIMIT 1'
);
$doctorStmt->execute([(int)$doctor['id']]);
$doctorProfile = $doctorStmt->fetch();

$hospitalName = $doctorProfile['clinic'] ?? '';

if (trim($hospitalName) === '') {
    $hospitalName = 'Clinic not configured';
}

// Generate a secure verification code.
// Only its SHA-256 hash is stored in the database.
$verificationCode = 'MOM-' . strtoupper(bin2hex(random_bytes(4)));
$codeHash = hash('sha256', $verificationCode);

$expiresAt = gmdate(
    'Y-m-d H:i:s',
    time() + (15 * 60)
);

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "INSERT INTO e_prescriptions (
            prescription_code_hash,
            doctor_user_id,
            patient_user_id,
            doctor_name,
            hospital_name,
            diagnosis_note,
            doctor_instructions,
            expires_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $codeHash,
        (int)$doctor['id'],
        $patientId,
        $doctor['name'],
        $hospitalName,
        trim((string)($input['diagnosis_note'] ?? '')),
        trim((string)($input['doctor_instructions'] ?? '')),
        $expiresAt
    ]);

    $prescriptionId = (int)$pdo->lastInsertId();

    $itemStmt = $pdo->prepare(
        "INSERT INTO e_prescription_items (
            prescription_id,
            medicine_name,
            strength,
            dosage,
            frequency,
            duration,
            quantity,
            instructions
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );

    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new Exception('Invalid medicine item');
        }

        $medicineName = trim(
            (string)($item['medicine_name'] ?? '')
        );

        $dosage = trim((string)($item['dosage'] ?? ''));
        $frequency = trim((string)($item['frequency'] ?? ''));
        $duration = trim((string)($item['duration'] ?? ''));

        if (
            $medicineName === '' ||
            $dosage === '' ||
            $frequency === '' ||
            $duration === ''
        ) {
            throw new Exception(
                'Medicine name, dosage, frequency and duration are required'
            );
        }

        $itemStmt->execute([
            $prescriptionId,
            $medicineName,
            trim((string)($item['strength'] ?? '')),
            $dosage,
            $frequency,
            $duration,
            trim((string)($item['quantity'] ?? '')),
            trim((string)($item['instructions'] ?? ''))
        ]);
    }

    $pdo->commit();

    respond(201, [
        'success' => true,
        'message' => 'Prescription created successfully',
        'prescription_id' => $prescriptionId,
        'verification_code' => $verificationCode,
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($expiresAt . ' UTC'))
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respond(400, [
        'success' => false,
        'message' => 'Unable to create prescription. Check the submitted details.'
    ]);
}
