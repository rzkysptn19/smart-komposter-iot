<?php
/**
 * api/receive_sensor.php
 * Endpoint utama penerimaan data sensor dari ESP32.
 * Mengevaluasi kondisi kompos, mencatat notifikasi, dan menjalankan pengaman otomatis.
 *
 * Method : POST (JSON)
 * Auth   : X-Device-Token header (ESP32)
 * Body   : { "suhu": float, "kelembaban": float, "moisture_adc": int (opsional) }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();
updateDeviceHeartbeat($pdo, [
    'device_name' => 'ESP32 Smart Komposter',
    'message'     => 'sensor_data_received',
]);

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$suhu       = isset($input['suhu'])       ? (float)$input['suhu']       : null;
$kelembaban = isset($input['kelembaban']) ? (float)$input['kelembaban'] : null;

if ($suhu === null || $kelembaban === null || !isSensorValid($suhu, $kelembaban)) {
    jsonResponse(['success' => false, 'message' => 'Parameter suhu dan kelembaban tidak valid. Rentang yang diizinkan: 0-100°C dan 0-100%.'], 422);
}

// Gunakan rata-rata 5 pembacaan terakhir (termasuk pembacaan saat ini) untuk menentukan status.
$averageForStatus = getAverageSensorWithCurrent($pdo, $suhu, $kelembaban, 4);
$evaluation       = evaluateStableCondition($pdo, $averageForStatus['suhu'], $averageForStatus['kelembaban'], 3);

$stmt = $pdo->prepare("INSERT INTO sensor_data (suhu, kelembaban, data_source, status_kondisi, rekomendasi) VALUES (?, ?, 'sensor_device', ?, ?)");
$stmt->execute([$suhu, $kelembaban, $evaluation['status'], $evaluation['recommendation']]);

// Notifikasi Telegram kondisi sensor.
$telegramSent = false;
if ($evaluation['should_notify'] && shouldSendNotification($pdo, $evaluation['status'], 'sensor')) {
    $message      = buildTelegramSensorMessage($evaluation, $averageForStatus, $suhu, $kelembaban);
    $telegramSent = sendTelegramNotification($message);

    $notifStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, ?)');
    $notifStmt->execute(['sensor', $evaluation['status'], $evaluation['recommendation'], $telegramSent ? 1 : 0]);
}

// Pengaman otomatis aktuator.
$autoFailSafe = createAutoFailSafeCommands($pdo, $evaluation['status']);

// Notifikasi Telegram kematangan kompos.
$process        = getActiveCompostProcess($pdo);
$maturityStatus = null;
if ($process) {
    $avgSensor    = getAverageSensor($pdo, 5);
    $ageDays      = getCompostAgeDays($process);
    $latestCheck  = getLatestMaturityCheck($pdo, (int) $process['id_process']);
    $checkScore   = $latestCheck ? (int) $latestCheck['score'] : 0;
    $maturityStatus = getMaturityStatus($ageDays, $avgSensor['suhu'], $avgSensor['kelembaban'], $checkScore, $process, $latestCheck);

    if ($maturityStatus['notify'] && shouldSendNotification($pdo, $maturityStatus['status'], 'kematangan')) {
        $maturityMessage      = buildTelegramMaturityMessage($maturityStatus, $ageDays, $avgSensor);
        $maturityTelegramSent = sendTelegramNotification($maturityMessage);

        $notifStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, ?)');
        $notifStmt->execute(['kematangan', $maturityStatus['status'], $maturityStatus['message'], $maturityTelegramSent ? 1 : 0]);
        updateNextMaturityReminder($pdo, (int) $process['id_process'], 3);
    }
}

jsonResponse([
    'success'          => true,
    'status'           => $evaluation['status'],
    'recommendation'   => $evaluation['recommendation'],
    'status_basis'     => 'average_latest_readings_with_hysteresis_and_debounce',
    'latest_sensor'    => ['suhu' => $suhu, 'kelembaban' => $kelembaban],
    'average_for_status' => $averageForStatus,
    'stability'        => $evaluation['stability'] ?? null,
    'maturity_status'  => $maturityStatus,
    'telegram_sent'    => $telegramSent,
    'auto_mode'        => isAutoModeEnabled($pdo) ? 'on' : 'off',
    'auto_failsafe'    => $autoFailSafe,
]);
