<?php
// =============================================================================
// Momora AI - Voice Note Local Speech-To-Text Transcription Endpoint
// Endpoint: /ai/transcribe.php
// Method: POST
// =============================================================================

require_once __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Use POST method'
    ]);
}

$input = getInput();

try {
    // 1. Authenticate user
    $user = authenticateUser($pdo, 'patient');
    $userId = (int)$user['id'];

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'ai_chat';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    $uploadedRelativePath = null;
    $savedFilePath = null;
    $audioBytes = null;

    $fileKey = null;
    foreach (['audio', 'voice', 'file', 'recording'] as $k) {
        if (isset($_FILES[$k]) && is_array($_FILES[$k]) && !empty($_FILES[$k]['name'])) {
            $fileKey = $k;
            break;
        }
    }

    if ($fileKey) {
        $file = $_FILES[$fileKey];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            respond(400, [
                'success' => false,
                'message' => 'Audio upload failed (error code ' . $file['error'] . ')'
            ]);
        }

        if ($file['size'] > 25 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Audio recording exceeds maximum limit of 25 MB'
            ]);
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = 'wav';
        }

        $filename = 'voice_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        $savedFilePath = $uploadDir . DIRECTORY_SEPARATOR . $filename;

        if (!move_uploaded_file($file['tmp_name'], $savedFilePath)) {
            respond(500, [
                'success' => false,
                'message' => 'Failed to store audio recording on server'
            ]);
        }

        $uploadedRelativePath = 'uploads/ai_chat/' . $filename;
        $audioBytes = file_get_contents($savedFilePath);
    } elseif (!empty($input['audio_base64'])) {
        $rawB64 = $input['audio_base64'];
        if (strpos($rawB64, 'base64,') !== false) {
            $rawB64 = explode('base64,', $rawB64)[1];
        }
        $decoded = base64_decode($rawB64, true);
        if ($decoded !== false && strlen($decoded) > 0) {
            $filename = 'voice_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.wav';
            $savedFilePath = $uploadDir . DIRECTORY_SEPARATOR . $filename;
            file_put_contents($savedFilePath, $decoded);
            $uploadedRelativePath = 'uploads/ai_chat/' . $filename;
            $audioBytes = $decoded;
        }
    }

    if (!$savedFilePath || !$audioBytes) {
        respond(422, [
            'success' => false,
            'message' => 'No valid audio data provided for transcription'
        ]);
    }

    // 2. Call local Python FastAPI offline transcription service
    $fastApiUrl = 'http://127.0.0.1:8000/transcribe';
    $ch = curl_init($fastApiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    // Send multipart file to FastAPI
    if (class_exists('CURLFile')) {
        $cfile = new CURLFile($savedFilePath, 'audio/wav', basename($savedFilePath));
        curl_setopt($ch, CURLOPT_POSTFIELDS, ['file' => $cfile]);
    } else {
        $b64 = base64_encode($audioBytes);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['audio_base64' => $b64]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    $transcribedText = '';
    $sttError = null;

    if ($response && $httpCode === 200) {
        $result = json_decode($response, true);
        if (is_array($result) && !empty($result['success'])) {
            $transcribedText = trim($result['text'] ?? '');
        } else {
            $sttError = $result['error'] ?? 'Recognition produced no text';
        }
    } else {
        $sttError = $curlError ?: "FastAPI STT service returned HTTP $httpCode";
    }

    respond(200, [
        'success' => true,
        'message' => !empty($transcribedText) ? 'Voice transcribed successfully' : 'Recording saved, no distinct speech detected',
        'data' => [
            'text' => $transcribedText,
            'audio_url' => $uploadedRelativePath,
            'error' => $sttError
        ]
    ]);

} catch (Exception $e) {
    respond(500, [
        'success' => false,
        'message' => 'Transcription failed: ' . $e->getMessage()
    ]);
}
