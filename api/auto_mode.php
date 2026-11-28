<?php
/**
 * api/auto_mode.php
 * Toggle mode otomatis (auto_mode ON/OFF).
 *
 * Method : POST (JSON)
 * Auth   : Session login (user)
 * Body   : { "mode": "on"|"off" }
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak: Operasi ini memerlukan hak akses Administrator.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
initializeApplicationSchema($pdo);
verifyCsrfTokenOrFail();

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

$mode = $input['mode'] ?? '';

if (!in_array($mode, ['on', 'off'], true)) {
    jsonResponse(['success' => false, 'message' => 'Pilihan mode tidak valid.'], 400);
}

if ($mode === 'on' && !isEspOnline($pdo)) {
    jsonResponse([
        'success' => false,
        'message' => 'Mode otomatis belum bisa dinyalakan karena ESP32 offline. Hubungkan WiFi ESP32 terlebih dahulu.',
    ], 409);
}

setSetting($pdo, 'auto_mode', $mode);

jsonResponse([
    'success' => true,
    'mode'    => $mode,
    'message' => $mode === 'on'
        ? 'Mode otomatis ON. Pengaman otomatis akan membantu jika kondisi kompos kurang aman.'
        : 'Mode otomatis OFF. Sistem tetap membaca data, memberi peringatan, dan menunggu tombol manual.',
]);
