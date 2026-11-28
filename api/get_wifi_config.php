<?php
/**
 * api/get_wifi_config.php
 * Endpoint polling ESP32 untuk mengambil instruksi penggantian / reset Wi-Fi jarak jauh.
 *
 * Method : GET (ambil antrean) / POST (konfirmasi sudah diterapkan sebelum ESP restart)
 * Auth   : X-Device-Token header (ESP32)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $msg = trim((string)($input['message'] ?? 'Konfigurasi Wi-Fi diterapkan oleh ESP32.'));
    acknowledgeWifiRemoteConfig($pdo, $msg);

    jsonResponse([
        'success' => true,
        'message' => 'Konfirmasi Wi-Fi dicatat dan antrean dibersihkan.',
    ]);
}

$cfg = getWifiRemoteConfig($pdo);
$hasUpdate = in_array($cfg['action'], ['switch', 'reset'], true);

if (!$hasUpdate) {
    jsonResponse([
        'success'    => true,
        'has_update' => false,
    ]);
}

// Proteksi: Kredensial Wi-Fi hanya boleh ditransmisikan melalui protokol aman HTTPS atau lokal.
// Jangan mempercayai header X-Forwarded-Proto langsung dari client tanpa verifikasi upstream proxy terpercaya.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
           || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
$isLocalhost = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);

if (!$isHttps && !$isLocalhost) {
    jsonResponse([
        'success'    => false,
        'message'    => 'Pengambilan kredensial Wi-Fi ditolak: Wajib menggunakan protokol aman HTTPS.',
    ], 403);
}

jsonResponse([
    'success'    => true,
    'has_update' => true,
    'action'     => $cfg['action'],
    'ssid'       => $cfg['ssid'],
    'password'   => $cfg['password'],
]);
