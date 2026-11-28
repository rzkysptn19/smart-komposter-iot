-- ============================================================
-- Smart Komposter: Reset Data Dummy & Data Testing
-- ============================================================
-- Skrip ini mengosongkan tabel-tabel data operasional/testing
-- dan mengembalikan status ke kondisi bersih (zero-state).
--
-- Data Master yang TETAP AMAN (TIDAK Dihapus):
-- 1. users (Akun administrator)
-- 2. process_stages (Definisi 8 tahapan proses)
-- 3. app_settings (Konfigurasi aplikasi)
-- 4. moisture_calibration (Nilai kalibrasi ADC)
-- ============================================================

USE smart_komposter;

-- 1. Kosongkan riwayat data sensor
TRUNCATE TABLE sensor_data;

-- 2. Kosongkan sesi siklus proses pengomposan
TRUNCATE TABLE compost_process;

-- 3. Kosongkan riwayat checklist kematangan
TRUNCATE TABLE maturity_checks;

-- 4. Kosongkan riwayat perintah kontrol aktuator
TRUNCATE TABLE control_command;

-- 5. Kosongkan riwayat log notifikasi Telegram
TRUNCATE TABLE notification_log;

-- 6. Reset progres 8 tahapan ke status 'belum' (siaga) tanpa catatan lama
UPDATE user_stage_progress
SET status = 'belum',
    note = NULL,
    updated_at = NOW();

-- 7. Reset state kestabilan status telemetri ke kondisi awal
UPDATE compost_status_state
SET stable_status = NULL,
    candidate_status = NULL,
    candidate_count = 0,
    candidate_first_seen = NULL,
    last_temperature_avg = NULL,
    last_moisture_avg = NULL
WHERE id_state = 1;

-- 8. Reset status perangkat dan throttle login jika ada
TRUNCATE TABLE login_throttle;

-- 9. Pastikan mode otomatis mati sampai diaktifkan kembali oleh user
UPDATE app_settings
SET setting_value = 'off'
WHERE setting_key = 'auto_mode';

UPDATE app_settings
SET setting_value = '0'
WHERE setting_key IN ('moisture_current_adc', 'moisture_current_percent');
