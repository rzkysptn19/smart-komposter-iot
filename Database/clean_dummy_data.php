<?php
/**
 * Database/clean_dummy_data.php
 * Skrip pembersih data dummy & pengembalian status ke zero-state.
 * Jalankan via CLI: php Database/clean_dummy_data.php
 */
if (php_sapi_name() !== 'cli') {
    die("Skrip ini hanya dapat dijalankan melalui antarmuka baris perintah (CLI).\n");
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

echo "=== Membersihkan Data Dummy Smart Komposter ===\n";

try {
    initializeApplicationSchema($pdo);

    $pdo->exec("TRUNCATE TABLE sensor_data");
    echo "[OK] Tabel sensor_data dikosongkan.\n";

    $pdo->exec("TRUNCATE TABLE compost_process");
    echo "[OK] Tabel compost_process dikosongkan.\n";

    $pdo->exec("TRUNCATE TABLE maturity_checks");
    echo "[OK] Tabel maturity_checks dikosongkan.\n";

    $pdo->exec("TRUNCATE TABLE control_command");
    echo "[OK] Tabel control_command dikosongkan.\n";

    $pdo->exec("TRUNCATE TABLE notification_log");
    echo "[OK] Tabel notification_log dikosongkan.\n";

    try {
        $pdo->exec("TRUNCATE TABLE login_throttle");
        echo "[OK] Tabel login_throttle dikosongkan.\n";
    } catch (Throwable $e) {}

    $pdo->exec("UPDATE user_stage_progress SET status = 'belum', note = NULL, updated_at = NOW()");
    echo "[OK] Status tahapan di-reset ke kondisi awal ('belum').\n";

    $pdo->exec("UPDATE compost_status_state SET stable_status = NULL, candidate_status = NULL, candidate_count = 0, candidate_first_seen = NULL, last_temperature_avg = NULL, last_moisture_avg = NULL WHERE id_state = 1");
    echo "[OK] Status stabil telemetri di-reset.\n";

    $pdo->exec("UPDATE app_settings SET setting_value = 'off' WHERE setting_key = 'auto_mode'");
    $pdo->exec("UPDATE app_settings SET setting_value = '0' WHERE setting_key IN ('moisture_current_adc', 'moisture_current_percent')");
    echo "[OK] Konfigurasi app_settings di-reset ke nilai default.\n";

    echo "\n[SELESAI] Seluruh data dummy berhasil dibersihkan total!\n";
} catch (Throwable $e) {
    echo "[ERROR] Gagal membersihkan data: " . $e->getMessage() . "\n";
    exit(1);
}
