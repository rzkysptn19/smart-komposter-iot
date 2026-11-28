<?php
/**
 * api/command_status.php
 * ESP32 melaporkan status perintah secara real-time (running / done / failed).
 *
 * Method : POST (JSON)
 * Auth   : X-Device-Token header (ESP32)
 * Body   : { "id_command": int, "status": "running"|"done"|"failed", "message": string }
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
$status    = $input['status'] ?? '';
$message   = trim((string)($input['message'] ?? ''));

if ($idCommand <= 0 || !in_array($status, ['running', 'done', 'failed'], true)) {
    jsonResponse(['success' => false, 'message' => 'ID command atau status tidak valid.'], 400);
}

$stmt = $pdo->prepare('SELECT * FROM control_command WHERE id_command = ? LIMIT 1');
$stmt->execute([$idCommand]);
$command = $stmt->fetch();

if (!$command) {
    jsonResponse(['success' => false, 'message' => 'Command tidak ditemukan.'], 404);
}

if ($status === 'running') {
    // Validasi state: cegah penghidupan kembali perintah yang sudah di-stop/dibatalkan oleh user
    if (!empty($command['stop_requested']) || in_array($command['status'], ['done', 'failed'], true)) {
        jsonResponse([
            'success'        => false,
            'stop_requested' => true,
            'status'         => $command['status'],
            'message'        => 'Perintah sudah dihentikan atau dibatalkan dari dashboard. Matikan aktuator.',
        ], 409);
    }

    $stmt = $pdo->prepare("UPDATE control_command
        SET status          = 'running',
            started_at      = COALESCE(started_at, NOW()),
            stopped_at      = NULL,
            finished_at     = NULL,
            runtime_seconds = 0,
            esp_message     = ?
        WHERE id_command = ? AND status = 'pending'");
    $stmt->execute([$message ?: 'ESP32 mulai menjalankan perintah', $idCommand]);
} elseif ($status === 'done') {
    $stmt = $pdo->prepare("UPDATE control_command
        SET status          = 'done',
            finished_at     = NOW(),
            stopped_at      = NOW(),
            executed_at     = NOW(),
            runtime_seconds = CASE
                WHEN started_at IS NULL THEN 0
                ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW()))
            END,
            esp_message     = ?
        WHERE id_command = ?");
    $stmt->execute([$message ?: 'Perintah selesai dijalankan ESP32', $idCommand]);
} else {
    $stmt = $pdo->prepare("UPDATE control_command
        SET status          = 'failed',
            finished_at     = NOW(),
            stopped_at      = NOW(),
            executed_at     = NOW(),
            runtime_seconds = CASE
                WHEN started_at IS NULL THEN 0
                ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW()))
            END,
            esp_message     = ?
        WHERE id_command = ?");
    $stmt->execute([$message ?: 'ESP32 gagal menjalankan perintah', $idCommand]);
}

jsonResponse([
    'success'    => true,
    'message'    => 'Status nyata dari ESP32 berhasil disimpan.',
    'id_command' => $idCommand,
    'status'     => $status,
]);
