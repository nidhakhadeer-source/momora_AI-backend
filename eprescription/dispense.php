
<?php
require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'POST method required'
    ]);
}

$verificationCode = strtoupper(trim(
    $_POST['verification_code'] ?? ''
));

$pharmacyName = trim(
    (string)($_POST['pharmacy_name'] ?? '')
);

$pharmacistName = trim(
    (string)($_POST['pharmacist_name'] ?? '')
);

if (
    $verificationCode === '' ||
    $pharmacyName === '' ||
    $pharmacistName === ''
) {
    respond(400, [
        'success' => false,
        'message' => 'Verification code, pharmacy and pharmacist name are required'
    ]);
}

$codeHash = hash('sha256', $verificationCode);

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT prescription_id
         FROM e_prescriptions
         WHERE prescription_code_hash = ?
           AND status = 'issued'
           AND expires_at > UTC_TIMESTAMP()
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([$codeHash]);
    $prescription = $stmt->fetch();

    if (!$prescription) {
        $pdo->rollBack();

        respond(404, [
            'success' => false,
            'message' => 'Invalid, expired, or already dispensed code'
        ]);
    }

    $updateStmt = $pdo->prepare(
        "UPDATE e_prescriptions
         SET status = 'dispensed',
             dispensed_at = UTC_TIMESTAMP(),
             pharmacy_name = ?,
             pharmacist_name = ?
         WHERE prescription_id = ?
           AND status = 'issued'"
    );

    $updateStmt->execute([
        $pharmacyName,
        $pharmacistName,
        (int)$prescription['prescription_id']
    ]);

    if ($updateStmt->rowCount() !== 1) {
        $pdo->rollBack();

        respond(409, [
            'success' => false,
            'message' => 'Prescription could not be dispensed'
        ]);
    }

    $pdo->commit();

    respond(200, [
        'success' => true,
        'message' => 'Prescription marked as dispensed'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    respond(500, [
        'success' => false,
        'message' => 'Unable to dispense prescription'
    ]);
}
