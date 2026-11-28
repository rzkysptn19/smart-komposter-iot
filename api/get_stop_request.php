<?php
/**
 * api/get_stop_request.php
 * ESP32 mengecek apakah user menekan tombol OFF untuk perintah yang sedang berjalan.
 *
 * Method : GET
 * Auth   : X-Device-Token header (ESP32)
 * Params : id_command (wajib)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

$idCommand = isset($_GET['id_command']) ? (int) $_GET['id_command'] : 0;
if ($idCommand <= 0) {
    jsonResponse(['success' => false, 'message' => 'id_command wajib diisi.'], 400);
}

$stmt = $pdo->prepare('SELECT id_command, device, status, stop_requested, stop_requested_at, esp_message
    FROM control_command
    WHERE id_command = ?
    LIMIT 1');
$stmt->execute([$idCommand]);
$command = $stmt->fetch();

if (!$command) {
    jsonResponse(['success' => false, 'message' => 'Command tidak ditemukan.'], 404);
}

jsonResponse([
    'success' => true,
    'command' => [
        'id_command'        => (int) $command['id_command'],
        'device'            => $command['device'],
        'status'            => $command['status'],
        'stop_requested'    => !empty($command['stop_requested']),
        'stop_requested_at' => $command['stop_requested_at'] ?? null,
        'esp_message'       => $command['esp_message']       ?? null,
    ],
]);
