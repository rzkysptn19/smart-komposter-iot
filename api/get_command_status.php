<?php
/**
 * api/get_command_status.php
 * Dashboard polling status perintah yang sedang diproses ESP32.
 *
 * Method : GET
 * Auth   : Session login (user)
 * Params : id_command (opsional): jika tidak diisi, ambil perintah terbaru
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
expireStaleControlCommands($pdo);

$idCommand = isset($_GET['id_command']) ? (int) $_GET['id_command'] : 0;

if ($idCommand > 0) {
    $stmt = $pdo->prepare('SELECT * FROM control_command WHERE id_command = ? LIMIT 1');
    $stmt->execute([$idCommand]);
} else {
    $stmt    = $pdo->query("SELECT * FROM control_command WHERE status IN ('pending','running') ORDER BY id_command DESC LIMIT 1");
    $command = $stmt->fetch();
    if (!$command) {
        $stmt = $pdo->query("SELECT * FROM control_command WHERE status IN ('done','failed') AND finished_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY id_command DESC LIMIT 1");
    }
}

$command = isset($command) && $command ? $command : $stmt->fetch();

if (!$command) {
    jsonResponse(['success' => true, 'has_command' => false]);
}

$now           = time();
$startedAt     = !empty($command['started_at'])  ? strtotime($command['started_at'])  : null;
$finishedAt    = !empty($command['finished_at']) ? strtotime($command['finished_at']) : null;
$stoppedAt     = !empty($command['stopped_at'])  ? strtotime($command['stopped_at'])  : $finishedAt;
$duration      = (int) $command['duration'];
$status        = (string) $command['status'];
$storedRuntime = isset($command['runtime_seconds']) ? (int) $command['runtime_seconds'] : 0;

if ($status === 'running' && $startedAt) {
    $elapsed = max(0, $now - $startedAt);
} elseif ($startedAt && $stoppedAt) {
    $elapsed = max(0, $storedRuntime > 0 ? $storedRuntime : ($stoppedAt - $startedAt));
} else {
    $elapsed = max(0, $storedRuntime);
}

$remaining = $status === 'running' ? max(0, $duration - $elapsed) : 0;

jsonResponse([
    'success'     => true,
    'has_command' => true,
    'server_time' => date('Y-m-d H:i:s'),
    'command'     => [
        'id_command'        => (int) $command['id_command'],
        'device'            => $command['device'],
        'command'           => $command['command'],
        'duration'          => $duration,
        'status'            => $status,
        'created_at'        => $command['created_at'],
        'started_at'        => $command['started_at']        ?? null,
        'finished_at'       => $command['finished_at']       ?? null,
        'stopped_at'        => $command['stopped_at']        ?? null,
        'executed_at'       => $command['executed_at']       ?? null,
        'esp_message'       => $command['esp_message']       ?? null,
        'elapsed_seconds'   => $elapsed,
        'runtime_seconds'   => $elapsed,
        'remaining_seconds' => $remaining,
        'stop_requested'    => !empty($command['stop_requested']),
        'stop_requested_at' => $command['stop_requested_at'] ?? null,
    ],
]);
