<?php
/**
 * api/command_done.php
 * Endpoint lama untuk ESP32 melaporkan penyelesaian perintah.
 * Dipertahankan agar firmware lama tetap kompatibel.
 * Firmware baru sebaiknya menggunakan command_status.php.
 *
 * Method : POST (JSON)
 * Auth   : X-Device-Token header (ESP32)
 * Body   : { "id_command": int, "status": "done"|"failed", "message": string }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$idCommand = isset($input['id_command']) ? (int) $input['id_command'] : 0;
$status    = $input['status'] ?? 'done';
$message   = trim((string)($input['message'] ?? ''));

if ($idCommand <= 0 || !in_array($status, ['done', 'failed'], true)) {
    jsonResponse(['success' => false, 'message' => 'ID command atau status tidak valid.'], 400);
}

$stmt = $pdo->prepare("UPDATE control_command
    SET status          = ?,
        finished_at     = NOW(),
        stopped_at      = NOW(),
        executed_at     = NOW(),
        runtime_seconds = CASE
            WHEN started_at IS NULL THEN 0
            ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW()))
        END,
        esp_message     = ?
    WHERE id_command = ? AND status IN ('pending', 'running')");
$stmt->execute([$status, $message ?: 'Status diperbarui melalui endpoint command_done', $idCommand]);

if ($stmt->rowCount() === 0) {
    jsonResponse(['success' => false, 'message' => 'Perintah tidak ditemukan atau sudah tidak dalam status aktif.'], 409);
}

jsonResponse(['success' => true, 'message' => 'Status command berhasil diperbarui.']);
