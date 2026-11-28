<?php
/**
 * api/wifi_config.php
 * Mengatur perubahan Wi-Fi ESP32 jarak jauh dari dashboard (ketika ESP32 online)
 * serta memantau info SSID dan IP lokal perangkat.
 *
 * Method : GET / POST (JSON)
 * Auth   : Session login + CSRF Token (POST)
 */
require_once __DIR__ . '/../includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
initializeApplicationSchema($pdo);

try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $esp = getEspConnectionState($pdo);
    $cfg = getWifiRemoteConfig($pdo);

    jsonResponse([
        'success' => true,
        'esp_connection' => $esp,
        'wifi_remote' => [
            'has_pending' => in_array($cfg['action'], ['switch', 'reset'], true),
            'action'      => $cfg['action'],
            'target_ssid' => $cfg['ssid'],
            'updated_at'  => $cfg['updated_at'],
            'last_result' => $cfg['last_result'],
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

if (($_SESSION['role'] ?? '') !== 'admin') {
    jsonResponse(['success' => false, 'message' => 'Akses ditolak: Operasi konfigurasi Wi-Fi memerlukan hak akses Administrator.'], 403);
}

verifyCsrfTokenOrFail();

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = trim((string)($input['action'] ?? ''));

if ($action === 'cancel') {
    acknowledgeWifiRemoteConfig($pdo, 'Perubahan Wi-Fi dibatalkan oleh pengguna.');
    jsonResponse([
        'success' => true,
        'message' => 'Antrean perubahan Wi-Fi berhasil dibatalkan.',
    ]);
}

if (!isEspOnline($pdo)) {
    jsonResponse([
        'success' => false,
        'message' => 'ESP32 sedang tidak terhubung ke internet/server. Penggantian Wi-Fi jarak jauh hanya bisa dilakukan saat alat online. Jika Wi-Fi lama mati/diganti, sambungkan HP Anda ke hotspot "SmartKomposter-Setup" (buka 192.168.4.1).',
    ], 409);
}

if ($action === 'reset') {
    queueWifiRemoteConfig($pdo, 'reset', '', '');
    jsonResponse([
        'success' => true,
        'message' => 'Perintah buka mode hotspot setup tersimpan! Dalam maksimal 10 detik, ESP32 akan mereset Wi-Fi tersimpan dan menyalakan hotspot "SmartKomposter-Setup" (alamat 192.168.4.1).',
    ]);
}

if ($action === 'switch') {
    $ssid     = trim((string)($input['ssid'] ?? ''));
    $password = (string)($input['password'] ?? '');

    if ($ssid === '' || strlen($ssid) > 32) {
        jsonResponse([
            'success' => false,
            'message' => 'Nama Wi-Fi (SSID) wajib diisi dan maksimal 32 karakter.',
        ], 422);
    }

    if (strlen($password) > 64) {
        jsonResponse([
            'success' => false,
            'message' => 'Password Wi-Fi maksimal 64 karakter.',
        ], 422);
    }

    queueWifiRemoteConfig($pdo, 'switch', $ssid, $password);
    jsonResponse([
        'success' => true,
        'message' => 'Kredensial Wi-Fi baru "' . $ssid . '" disimpan! ESP32 akan mengambil konfigurasi ini dalam maksimal 10 detik lalu restart untuk terhubung ke "' . $ssid . '". (Pastikan jaringan 2.4GHz; jika gagal dalam 15 detik, ESP32 otomatis membuka hotspot SmartKomposter-Setup).',
    ]);
}

jsonResponse(['success' => false, 'message' => 'Aksi Wi-Fi tidak dikenali.'], 400);
