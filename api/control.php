<?php
/**
 * api/control.php
 * Mengirim perintah ON/OFF ke aktuator (kipas / pengaduk) melalui dashboard.
 *
 * Method : POST (JSON)
 * Auth   : Session login (user)
 * Body   : { "device": "kipas"|"pengaduk", "action": "ON"|"OFF" }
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
expireStaleControlCommands($pdo);
verifyCsrfTokenOrFail();

$input  = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

$device = $input['device'] ?? '';
$action = strtoupper(trim((string)($input['action'] ?? 'ON')));

if (!in_array($device, ['pengaduk', 'kipas'], true)) {
    jsonResponse(['success' => false, 'message' => 'Alat yang dipilih tidak valid.'], 400);
}
if (!in_array($action, ['ON', 'OFF'], true)) {
    jsonResponse(['success' => false, 'message' => 'Tombol yang dipilih tidak valid.'], 400);
}

$maxDuration = $device === 'kipas' ? 300 : 30;

if (!isEspOnline($pdo)) {
    jsonResponse([
        'success' => false,
        'message' => 'Alat sedang offline. Tombol akan aktif lagi setelah ESP32 online dan mengirim data terbaru.',
    ], 409);
}

if ($action === 'ON') {
    if (hasActiveCommand($pdo)) {
        jsonResponse([
            'success' => false,
            'message' => 'Masih ada perintah yang sedang diproses alat. Tunggu selesai atau tekan OFF pada alat yang sedang aktif.',
        ], 409);
    }

    $safeMessage = $device === 'kipas'
        ? 'MANUAL: Menunggu ESP32 menjalankan kipas. Demi keamanan, kipas akan berhenti otomatis maksimal 300 detik jika OFF tidak ditekan.'
        : 'MANUAL: Menunggu ESP32 menjalankan pengaduk. Demi keamanan, pengaduk akan berhenti otomatis maksimal 30 detik jika OFF tidak ditekan.';

    $stmt = $pdo->prepare('INSERT INTO control_command (device, command, duration, status, esp_message, stop_requested) VALUES (?, "ON", ?, "pending", ?, 0)');
    $stmt->execute([$device, $maxDuration, $safeMessage]);
    $idCommand = (int) $pdo->lastInsertId();

    jsonResponse([
        'success'    => true,
        'id_command' => $idCommand,
        'device'     => $device,
        'duration'   => $maxDuration,
        'status'     => 'pending',
        'action'     => 'ON',
        'message'    => "Perintah ON untuk {$device} dikirim. Menunggu alat mulai berjalan.",
    ]);
}

// Aksi OFF: batalkan jika masih pending, atau kirim stop_requested jika sedang running.
$active = getLatestActiveCommandByDevice($pdo, $device);
if (!$active) {
    jsonResponse([
        'success' => false,
        'message' => 'Tidak ada alat yang sedang aktif atau menunggu perintah untuk pilihan ini.',
    ], 404);
}

if ($active['status'] === 'pending') {
    $stmt = $pdo->prepare("UPDATE control_command
        SET status          = 'failed',
            finished_at     = NOW(),
            stopped_at      = NOW(),
            executed_at     = NOW(),
            runtime_seconds = 0,
            esp_message     = ?
        WHERE id_command = ?");
    $stmt->execute(['Dibatalkan user sebelum dijalankan ESP32.', (int)$active['id_command']]);

    jsonResponse([
        'success'    => true,
        'id_command' => (int)$active['id_command'],
        'device'     => $device,
        'action'     => 'OFF',
        'status'     => 'failed',
        'message'    => 'Perintah dibatalkan sebelum alat mulai berjalan.',
    ]);
}

$stmt = $pdo->prepare("UPDATE control_command
    SET stop_requested    = 1,
        stop_requested_at = NOW(),
        esp_message       = ?
    WHERE id_command = ?");
$stmt->execute(['STOP_REQUESTED: User menekan OFF dari dashboard.', (int)$active['id_command']]);

jsonResponse([
    'success'    => true,
    'id_command' => (int)$active['id_command'],
    'device'     => $device,
    'action'     => 'OFF',
    'status'     => 'running',
    'message'    => 'Tombol OFF sudah dikirim. Menunggu alat berhenti.',
]);
