<?php
/**
 * api/device_moisture_adc.php
 * ESP32 melaporkan nilai ADC mentah sensor kelembaban.
 * Digunakan untuk keperluan kalibrasi sensor.
 *
 * Method : POST (JSON)
 * Auth   : X-Device-Token header (ESP32)
 * Body   : { "adc": int (0–4095), "percent": int (0–100) }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$adc     = isset($input['adc'])     ? (int)$input['adc']     : -1;
$percent = isset($input['percent']) ? (int)$input['percent'] : null;

if ($adc < 0 || $adc > 4095) {
    jsonResponse(['ok' => false, 'success' => false, 'message' => 'Nilai ADC tidak valid.'], 422);
}

$lastAdc = (int)getSetting($pdo, 'moisture_current_adc', '-1');
if ($adc !== $lastAdc) {
    setSetting($pdo, 'moisture_current_adc',            (string)$adc);
    setSetting($pdo, 'moisture_current_adc_updated_at', date('Y-m-d H:i:s'));
}
if ($percent !== null) {
    $lastPercent = (int)getSetting($pdo, 'moisture_current_percent', '-1');
    $clampedPercent = max(0, min(100, $percent));
    if ($clampedPercent !== $lastPercent) {
        setSetting($pdo, 'moisture_current_percent', (string)$clampedPercent);
    }
}

jsonResponse([
    'ok'      => true,
    'success' => true,
    'adc'     => $adc,
    'percent' => $percent,
]);
