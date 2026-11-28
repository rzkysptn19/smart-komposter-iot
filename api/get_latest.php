<?php
/**
 * api/get_latest.php
 * Dashboard polling data terbaru: sensor, perintah, proses kompos, dan status ESP32.
 *
 * Method : GET
 * Auth   : Sesi Pengguna Aktif (User Session)
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Sesi login diperlukan untuk mengakses data telemetri.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
expireStaleControlCommands($pdo);

$latest       = getLatestRealtimeSensor($pdo);
$command      = $pdo->query("SELECT * FROM control_command WHERE status = 'pending' ORDER BY id_command ASC LIMIT 1")->fetch();
$process      = getDisplayCompostProcess($pdo);
$avgSensor    = getAverageSensor($pdo, 5);
$ageDays      = getCompostAgeDays($process);
$latestCheck  = getLatestMaturityCheck($pdo, $process ? (int) $process['id_process'] : null);
$checkScore   = $latestCheck ? (int) $latestCheck['score'] : 0;
$maturityStatus = getMaturityStatus($ageDays, $avgSensor['suhu'], $avgSensor['kelembaban'], $checkScore, $process, $latestCheck);

$espConnection = getEspConnectionState($pdo);

$chartStmt = $pdo->query("SELECT suhu, kelembaban, DATE_FORMAT(created_at, '%H:%i') AS waktu FROM sensor_data WHERE data_source = 'sensor_device' ORDER BY created_at DESC, id_data DESC LIMIT 10");
$chartRows = array_reverse($chartStmt ? $chartStmt->fetchAll() : []);

jsonResponse([
    'success'            => true,
    'server_time'        => date('Y-m-d H:i:s'),
    'esp_connection'     => $espConnection,
    'latest'             => $latest,
    'pending_command'    => $command,
    'process'            => $process,
    'process_active'     => ($process !== null && ($process['status'] ?? '') === 'aktif'),
    'age_days'           => $ageDays,
    'average_sensor'     => $avgSensor,
    'maturity_status'    => $maturityStatus,
    'auto_mode'          => isAutoModeEnabled($pdo) ? 'on' : 'off',
    'has_active_command' => hasActiveCommand($pdo),
    'chart_rows'         => $chartRows,
]);
