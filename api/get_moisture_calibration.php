<?php
/**
 * api/get_moisture_calibration.php
 * ESP32 mengambil nilai kalibrasi sensor kelembaban dari database.
 *
 * Method : GET
 * Auth   : X-Device-Token header (ESP32)
 * Response: { dry_adc, ideal_adc, wet_adc }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
initializeApplicationSchema($pdo);
requireValidDeviceToken();

// Pastikan nilai default tersedia jika belum pernah dikalibrasi.
$defaults = [
    'moisture_dry_adc'                => '370',
    'moisture_ideal_adc'              => '460',
    'moisture_wet_adc'                => '630',
    'moisture_current_adc'            => '0',
    'moisture_current_percent'        => '0',
    'moisture_current_adc_updated_at' => '-',
];
foreach ($defaults as $key => $value) {
    $stmt = $pdo->prepare('INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES (?, ?)');
    $stmt->execute([$key, $value]);
}

$dry   = (int)getSetting($pdo, 'moisture_dry_adc',   '370');
$ideal = (int)getSetting($pdo, 'moisture_ideal_adc', '460');
$wet   = (int)getSetting($pdo, 'moisture_wet_adc',   '630');

jsonResponse([
    'ok'        => true,
    'success'   => true,
    'dry_adc'   => $dry,
    'ideal_adc' => $ideal,
    'wet_adc'   => $wet,
]);
