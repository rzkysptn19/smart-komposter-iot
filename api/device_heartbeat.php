<?php
/**
 * api/device_heartbeat.php
 * ESP32 mengirim sinyal aktif (heartbeat) secara berkala.
 * Digunakan untuk memperbarui status online/offline perangkat di dashboard.
 *
 * Method : POST (JSON)
 * Auth   : X-Device-Token header (ESP32)
 * Body   : { "device_name": string, "local_ip": string, "wifi_ssid": string, "firmware": string, "message": string }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$payload               = is_array($input) ? $input : [];
$payload['ip_address'] = $_SERVER['REMOTE_ADDR'] ?? ($payload['ip_address'] ?? '');
updateDeviceHeartbeat($pdo, $payload);

jsonResponse([
    'success'        => true,
    'message'        => 'Heartbeat ESP32 diterima.',
    'esp_connection' => getEspConnectionState($pdo),
    'server_time'    => date('Y-m-d H:i:s'),
]);
