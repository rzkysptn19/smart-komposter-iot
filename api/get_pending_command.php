<?php
/**
 * api/get_pending_command.php
 * ESP32 mengambil perintah yang menunggu dieksekusi (status pending).
 *
 * Method : GET
 * Auth   : X-Device-Token header (ESP32)
 * Response: { has_command, command: { id_command, device, command, duration, ... } }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

$stmt    = $pdo->query("SELECT id_command, device, command, duration, status, created_at, started_at, stop_requested
    FROM control_command
    WHERE status = 'pending'
    ORDER BY id_command ASC
    LIMIT 1");
$command = $stmt->fetch();

if (!$command) {
    jsonResponse([
        'success'     => true,
        'has_command' => false,
        'message'     => 'Tidak ada perintah pending.',
    ]);
}

jsonResponse([
    'success'     => true,
    'has_command' => true,
    'command'     => [
        'id_command'     => (int) $command['id_command'],
        'device'         => $command['device'],
        'command'        => $command['command'],
        'duration'       => (int) $command['duration'],
        'status'         => $command['status'],
        'created_at'     => $command['created_at'],
        'started_at'     => $command['started_at']     ?? null,
        'stop_requested' => !empty($command['stop_requested']),
    ],
]);
