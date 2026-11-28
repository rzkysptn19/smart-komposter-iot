<?php
/**
 * includes/functions.php
 *
 * Pustaka fungsi utama Smart Komposter Web.
 * File ini di-require oleh semua halaman dan endpoint API.
 *
 * Bagian yang tersedia:
 *   §1  Schema initialization: pastikan tabel dan kolom ada di database
 *   §2  Device token auth: verifikasi token dari ESP32
 *   §3  App settings: baca/tulis pengaturan di tabel app_settings
 *   §4  Sensor evaluation: evaluasi kondisi kompos dari suhu dan kelembaban
 *   §5  Hysteresis & debounce: cegah status bolak-balik akibat noise
 *   §6  Sensor data helpers: ambil data sensor dari database
 *   §7  Process & maturity: siklus proses kompos dan cek kematangan
 *   §8  Control command: kirim dan pantau perintah aktuator
 *   §9  Telegram notification: bangun dan kirim notifikasi Telegram
 *   §10 Format helpers: format waktu, label, dan pesan
 *   §11 Stage sync & response: sinkronisasi tahapan dan helper jsonResponse
 *
 * @author  Rizky
 * @project Smart Komposter - Tugas Akhir 2025/2026
 */

// Gunakan WITA (Asia/Makassar) untuk seluruh tampilan waktu dan perhitungan NOW().
date_default_timezone_set('Asia/Makassar');

require_once __DIR__ . '/config.php';

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!columnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
}

function ensureSensorDataSchema(PDO $pdo): void
{
    // Histori lama tetap disimpan sebagai arsip. Data baru yang sah dari ESP32
    // diberi sumber sensor_device agar dashboard real-time tidak tercampur data lama/uji coba.
    try { ensureColumn($pdo, 'sensor_data', 'data_source', "VARCHAR(30) NOT NULL DEFAULT 'legacy_history' AFTER kelembaban"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX idx_sensor_source_created ON sensor_data (data_source, created_at, id_data)"); } catch (Throwable $e) {}
}

function getRequestDeviceToken(): string
{
    return trim((string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));
}

function requireValidDeviceToken(): void
{
    $expected = defined('SMART_COMPOSTER_DEVICE_TOKEN') ? (string)SMART_COMPOSTER_DEVICE_TOKEN : '';
    $provided = getRequestDeviceToken();

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        jsonResponse([
            'success' => false,
            'message' => 'Akses ditolak: token perangkat ESP32 tidak valid.'
        ], 401);
    }
}

function ensureControlCommandSchema(PDO $pdo): void
{
    try {
        $pdo->exec("ALTER TABLE control_command MODIFY status ENUM('pending','running','done','failed') DEFAULT 'pending'");
    } catch (Throwable $e) {
        // Abaikan jika hosting/database belum mendukung perubahan ENUM otomatis.
    }

    try { ensureColumn($pdo, 'control_command', 'started_at', 'TIMESTAMP NULL AFTER created_at'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'finished_at', 'TIMESTAMP NULL AFTER started_at'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'stopped_at', 'TIMESTAMP NULL AFTER finished_at'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'runtime_seconds', 'INT NOT NULL DEFAULT 0 AFTER stopped_at'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'esp_message', 'VARCHAR(255) NULL AFTER runtime_seconds'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'stop_requested', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER esp_message'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'control_command', 'stop_requested_at', 'TIMESTAMP NULL AFTER stop_requested'); } catch (Throwable $e) {}

    try { $pdo->exec("CREATE INDEX idx_control_status_device ON control_command (status, device)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX idx_control_created ON control_command (created_at)"); } catch (Throwable $e) {}
}

function initializeApplicationSchema(PDO $pdo): void
{
    try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}
    ensureSensorDataSchema($pdo);
    ensureControlCommandSchema($pdo);
    ensureApplicationSettingsSchema($pdo);
    ensureDeviceStatusSchema($pdo);
    ensureStatusStabilitySchema($pdo);
    syncDefaultCompostStages($pdo);
    ensureCompostProcessSchema($pdo);
    ensureMaturityChecksSchema($pdo);
    syncDefaultStageNotes($pdo);
    syncCompletedProcessesFromMaturityChecks($pdo);
    initializeNextMaturityCheckSchedule($pdo);
}

function ensureApplicationSettingsSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(80) PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES (?, ?)");
    $stmt->execute(['auto_mode', 'off']);
}


function ensureDeviceStatusSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS device_status (
        id_device TINYINT PRIMARY KEY,
        device_name VARCHAR(80) NOT NULL DEFAULT 'ESP32 Smart Komposter',
        last_seen DATETIME NOT NULL,
        ip_address VARCHAR(45) NULL,
        local_ip VARCHAR(45) NULL,
        wifi_ssid VARCHAR(120) NULL,
        firmware VARCHAR(80) NULL,
        message VARCHAR(255) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function updateDeviceHeartbeat(PDO $pdo, array $payload = []): void
{
    ensureDeviceStatusSchema($pdo);

    $deviceName = trim((string)($payload['device_name'] ?? 'ESP32 Smart Komposter'));
    $ipAddress = trim((string)($payload['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')));
    $rawLocalIp = trim((string)($payload['local_ip'] ?? ''));
    $localIp = filter_var($rawLocalIp, FILTER_VALIDATE_IP) ? $rawLocalIp : '';
    $wifiSsid = preg_replace('/[^\w\-\.\s]/', '', trim((string)($payload['wifi_ssid'] ?? '')));
    $firmware = trim((string)($payload['firmware'] ?? ''));
    $message = trim((string)($payload['message'] ?? 'online'));

    $stmt = $pdo->prepare("INSERT INTO device_status
        (id_device, device_name, last_seen, ip_address, local_ip, wifi_ssid, firmware, message)
        VALUES (1, ?, NOW(), ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            device_name = VALUES(device_name),
            last_seen = NOW(),
            ip_address = VALUES(ip_address),
            local_ip = VALUES(local_ip),
            wifi_ssid = VALUES(wifi_ssid),
            firmware = VALUES(firmware),
            message = VALUES(message)");
    $stmt->execute([
        substr($deviceName !== '' ? $deviceName : 'ESP32 Smart Komposter', 0, 80),
        substr($ipAddress, 0, 45),
        substr($localIp, 0, 45),
        substr($wifiSsid, 0, 120),
        substr($firmware, 0, 80),
        substr($message, 0, 255),
    ]);
}

function ensureStatusStabilitySchema(PDO $pdo): void
{
    // Tabel kecil untuk menyimpan status stabil terakhir.
    // Dipakai untuk hysteresis dan debounce agar status tidak bolak-balik akibat noise sensor.
    $pdo->exec("CREATE TABLE IF NOT EXISTS compost_status_state (
        id_state TINYINT PRIMARY KEY,
        stable_status VARCHAR(80) NULL,
        candidate_status VARCHAR(80) NULL,
        candidate_count INT NOT NULL DEFAULT 0,
        candidate_first_seen DATETIME NULL,
        last_temperature_avg DECIMAL(6,2) NULL,
        last_moisture_avg DECIMAL(6,2) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("INSERT IGNORE INTO compost_status_state (id_state, stable_status, candidate_status, candidate_count) VALUES (1, NULL, NULL, 0)");
}

function getSetting(PDO $pdo, string $key, string $default = ''): string
{
    try {
        ensureApplicationSettingsSchema($pdo);
        $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string)$value;
    } catch (Throwable $e) {
        return $default;
    }
}

function setSetting(PDO $pdo, string $key, string $value): void
{
    ensureApplicationSettingsSchema($pdo);
    $stmt = $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $stmt->execute([$key, $value]);
}

function isAutoModeEnabled(PDO $pdo): bool
{
    return getSetting($pdo, 'auto_mode', 'off') === 'on';
}

function isSensorValid(?float $temperature, ?float $moisture): bool
{
    if ($temperature === null || $moisture === null) return false;
    if ($temperature < 0 || $temperature > 90) return false;
    if ($moisture < 0 || $moisture > 100) return false;
    return true;
}

function evaluateCondition(float $temperature, float $moisture): array
{
    if (!isSensorValid($temperature, $moisture)) {
        return [
            'status' => 'Sensor Error',
            'level' => 'bahaya',
            'recommendation' => "Pembacaan sensor di luar batas wajar (<0°C atau >90°C, kelembaban <0% atau >100%).\n\n[Tindakan Pengguna]: Periksa fisik kabel dan posisi probe sensor suhu (DS18B20) serta sensor kelembaban di dalam drum, pastikan probe tertancap kokoh dan kabel tidak tersangkut pisau pengaduk.\n\n[Kontrol Alat]: Seluruh perintah aktuator dinonaktifkan otomatis demi keselamatan perangkat.",
            'fan_action' => false,
            'mixer_action' => false,
            'fan_duration' => 0,
            'mixer_duration' => 0,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 65 && $moisture < 40) {
        return [
            'status' => 'Bahaya Suhu Tinggi dan Kering',
            'level' => 'bahaya',
            'recommendation' => "Suhu kritis ekstrem (≥65°C) dan media sangat kering (<40%).\n\n[Tindakan Pengguna]: Segera siramkan air bersih 150–250 ml secara merata menggunakan botol semprot (spray) agar tidak becek di satu titik. Jangan tambahkan bahan kering baru.\n\n[Kontrol Alat]: Kipas aerasi dimatikan agar kelembaban tidak menguap keluar; pengaduk aktif 30 detik untuk mendistribusikan air.\n\n[Edukasi]: Suhu di atas 65°C tanpa kelembaban cukup dapat membunuh bakteri pengurai utama (thermal death) dan menghentikan penguraian.",
            'fan_action' => false,
            'mixer_action' => true,
            'fan_duration' => 0,
            'mixer_duration' => 30,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 65 && $moisture > 65) {
        return [
            'status' => 'Bahaya Suhu Tinggi dan Basah',
            'level' => 'bahaya',
            'recommendation' => "Suhu kritis panas (≥65°C) dan media terlalu basah (>65%).\n\n[Tindakan Pengguna]: Masukkan 2–3 genggam bahan kering berkarbon tinggi (sekam padi, daun kering cacah, atau serbuk gergaji kayu sengon) untuk menyerap lendir air dan mengembalikan rongga udara.\n\n[Kontrol Alat]: Kipas aerasi aktif 300 detik untuk membuang uap panas jenuh, dan pengaduk aktif 30 detik.\n\n[Edukasi]: Panas tinggi bercampur air berlebih memicu kondisi anaerobik yang menghasilkan gas berbau busuk tajam (amonia dan H2S).",
            'fan_action' => true,
            'mixer_action' => true,
            'fan_duration' => 300,
            'mixer_duration' => 30,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 65) {
        return [
            'status' => 'Bahaya Suhu Tinggi',
            'level' => 'bahaya',
            'recommendation' => "Suhu inti kompos mencapai batas bahaya (≥65°C) meskipun kelembaban masih ideal (40–65%).\n\n[Tindakan Pengguna]: Tunda penambahan sisa makanan dapur baru selama 1–2 hari ke depan agar aktivitas mikroba menstabilkan diri, dan pastikan tumpukan di tengah tidak terlalu padat.\n\n[Kontrol Alat]: Kipas aerasi aktif 300 detik dan pengaduk aktif 30 detik untuk memecah kantong panas (hotspot) di dalam drum.\n\n[Edukasi]: Sirkulasi udara diperlukan agar suhu turun ke zona termofilik yang aman (55–60°C).",
            'fan_action' => true,
            'mixer_action' => true,
            'fan_duration' => 300,
            'mixer_duration' => 30,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 55 && $moisture < 40) {
        return [
            'status' => 'Panas dan Kering',
            'level' => 'waspada',
            'recommendation' => "Fase termofilik aktif (55–64°C) tetapi kadar air mulai kurang (<40%).\n\n[Tindakan Pengguna]: Percikkan air bersih atau larutan bioaktivator (1 tutup botol EM4 + air) sekitar 100–150 ml secara bertahap ke permukaan kompos.\n\n[Kontrol Alat]: Kipas aerasi dimatikan agar kelembaban tidak menguap; pengaduk aktif 20 detik untuk meratakan air ke bagian bawah.\n\n[Edukasi]: Aktivitas bakteri yang cepat mengonsumsi banyak air; menjaga kelembaban di atas 40% mencegah penurunan suhu dini sebelum bahan terurai sempurna.",
            'fan_action' => false,
            'mixer_action' => true,
            'fan_duration' => 0,
            'mixer_duration' => 20,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 55 && $moisture > 65) {
        return [
            'status' => 'Panas dan Basah',
            'level' => 'bahaya',
            'recommendation' => "Suhu termofilik tinggi (55–64°C) namun kelembaban melebihi batas ideal (>65%).\n\n[Tindakan Pengguna]: Taburkan 1–2 genggam bahan cokelat/kering (sekam atau daun kering halus) untuk menyerap kelebihan air. Gemburkan media secara manual bila terasa padat.\n\n[Kontrol Alat]: Kipas aerasi aktif 300 detik untuk mendorong penguapan dan pengaduk aktif 30 detik.\n\n[Edukasi]: Air berlebih menutupi partikel organik dan menghalangi difusi oksigen ke bakteri termofilik.",
            'fan_action' => true,
            'mixer_action' => true,
            'fan_duration' => 300,
            'mixer_duration' => 30,
            'should_notify' => true,
        ];
    }

    if ($moisture >= 75) {
        return [
            'status' => 'Sangat Basah',
            'level' => 'bahaya',
            'recommendation' => "Media sangat basah (≥75%) berisiko tinggi membusuk anaerob.\n\n[Tindakan Pengguna]: Segera tambahkan bahan kering berpori (sekam bakar/mentah, serbuk gergaji, atau cacahan kardus cokelat tanpa tinta). Jika ada cairan lindi menggenang di dasar penampung, buka keran pembuangan lindi.\n\n[Kontrol Alat]: Kipas aerasi aktif 300 detik dan pengaduk aktif 30 detik untuk memasok oksigen segar.\n\n[Edukasi]: Kondisi anaerobik menghentikan kerja mikroba baik dan memicu pertumbuhan bakteri pembusuk yang berbau busuk dan asam.",
            'fan_action' => true,
            'mixer_action' => true,
            'fan_duration' => 300,
            'mixer_duration' => 30,
            'should_notify' => true,
        ];
    }

    if ($moisture < 35) {
        return [
            'status' => 'Sangat Kering',
            'level' => 'bahaya',
            'recommendation' => "Media sangat kering (<35%) sehingga penguraian terhenti.\n\n[Tindakan Pengguna]: Siramkan air bersih atau air cucian beras pertama sekitar 200–300 ml secara merata. Anda juga dapat menambahkan sisa sampah hijau basah (potongan sayuran berair/kulit buah) yang dicacah kecil.\n\n[Kontrol Alat]: Kipas aerasi dimatikan; pengaduk aktif 20 detik agar air menyerap ke seluruh bahan.\n\n[Edukasi]: Mikroba dekomposer membutuhkan lapisan air tipis untuk bergerak dan mencerna nutrisi organik; media kering membuat mikroba dorman.",
            'fan_action' => false,
            'mixer_action' => true,
            'fan_duration' => 0,
            'mixer_duration' => 20,
            'should_notify' => true,
        ];
    }

    if ($moisture >= 35 && $moisture < 40) {
        return [
            'status' => 'Kering',
            'level' => 'waspada',
            'recommendation' => "Kelembaban mulai rendah (35–39%).\n\n[Tindakan Pengguna]: Percikkan sedikit air (50–100 ml) atau campurkan sisa sayuran segar yang berair. Uji dengan meremas segenggam kompos: media ideal terasa seperti spons basah yang baru diperas (lembab tanpa meneteskan air).\n\n[Kontrol Alat]: Kipas aerasi dimatikan; pengaduk aktif 15 detik.\n\n[Edukasi]: Penyesuaian kelembaban secara dini menjaga mikroba tetap aktif dan mempertahankan suhu kerja pengomposan.",
            'fan_action' => false,
            'mixer_action' => true,
            'fan_duration' => 0,
            'mixer_duration' => 15,
            'should_notify' => true,
        ];
    }

    if ($moisture > 65 && $moisture < 75) {
        return [
            'status' => 'Terlalu Basah',
            'level' => 'waspada',
            'recommendation' => "Kelembaban melewati batas nyaman (65–74%).\n\n[Tindakan Pengguna]: Tambahkan 1 genggam sekam padi atau daun kering remas. Tunda memasukkan sampah berair tinggi (seperti semangka, melon, atau kuah masakan) selama 1 hari.\n\n[Kontrol Alat]: Kipas aerasi aktif 180 detik dan pengaduk aktif 20 detik untuk menguapkan air.\n\n[Edukasi]: Mempertahankan kelembaban di rentang 50–60% menjaga sirkulasi udara optimal dan mencegah penggumpalan media.",
            'fan_action' => true,
            'mixer_action' => true,
            'fan_duration' => 180,
            'mixer_duration' => 20,
            'should_notify' => true,
        ];
    }

    if ($temperature >= 55 && $temperature < 65 && $moisture >= 40 && $moisture <= 65) {
        return [
            'status' => 'Suhu Tinggi Terkendali',
            'level' => 'normal',
            'recommendation' => "Kondisi termofilik prima (suhu 55–64°C, kelembaban 40–65%).\n\n[Tindakan Pengguna]: Kondisi sudah sangat optimal! Tidak perlu menambah air maupun bahan kering. Jaga komposter tetap tertutup rapat agar panas alami tidak terbuang.\n\n[Kontrol Alat]: Kipas aerasi aktif preventif selama 60 detik untuk sirkulasi udara, pengaduk OFF.\n\n[Edukasi]: Suhu 55–60°C sangat penting untuk membunuh bibit gulma, telur serangga, dan patogen berbahaya secara alami.",
            'fan_action' => true,
            'mixer_action' => false,
            'fan_duration' => 60,
            'mixer_duration' => 0,
            'should_notify' => false,
        ];
    }

    if ($temperature >= 35 && $temperature < 55 && $moisture >= 40 && $moisture <= 65) {
        return [
            'status' => 'Proses Aktif Normal',
            'level' => 'normal',
            'recommendation' => "Kondisi dekomposisi mesofilik ideal (suhu 35–54°C, kelembaban 40–65%).\n\n[Tindakan Pengguna]: Penguraian berjalan sangat baik. Pengguna cukup melakukan pengadukan berkala 1–2 hari sekali dan memastikan tidak ada sampah anorganik (plastik/logam) yang masuk.\n\n[Kontrol Alat]: Kipas dan pengaduk OFF (biarkan mikroba bekerja alami).\n\n[Edukasi]: Populasi mikroorganisme pengurai beragam sedang merombak karbohidrat, selulosa, dan protein menjadi humus subur.",
            'fan_action' => false,
            'mixer_action' => false,
            'fan_duration' => 0,
            'mixer_duration' => 0,
            'should_notify' => false,
        ];
    }

    if ($temperature < 35 && $moisture >= 40 && $moisture <= 65) {
        return [
            'status' => 'Suhu Rendah / Stabil',
            'level' => 'info',
            'recommendation' => "Suhu stabil di rentang lingkungan (<35°C).\n\n[Tindakan Pengguna]: Bila proses baru dimulai (<4 hari), tambahkan sampah hijau kaya nitrogen (sisa sayur segar, potongan buah, ampas kopi) dan bioaktivator EM4 untuk memicu panas mikroba. Bila proses sudah berjalan lama (>14–21 hari), suhu dingin ini normal menandakan kompos mulai stabil menuju matang.\n\n[Kontrol Alat]: Kipas dan pengaduk OFF.\n\n[Edukasi]: Penurunan suhu di fase akhir adalah pertanda biologis bahwa penguraian bahan aktif telah tuntas.",
            'fan_action' => false,
            'mixer_action' => false,
            'fan_duration' => 0,
            'mixer_duration' => 0,
            'should_notify' => false,
        ];
    }

    return [
        'status' => 'Perlu Pemantauan',
        'level' => 'info',
        'recommendation' => "Kondisi memerlukan pengamatan.\n\n[Tindakan Pengguna]: Periksa fisik kompos secara langsung. Jika terasa becek dan berbau, tambahkan bahan kering (sekam/daun kering); jika terasa rapuh berdebu, tambahkan sedikit air dan bahan hijau bernitrogen.\n\n[Kontrol Alat]: Kipas dan pengaduk OFF.\n\n[Edukasi]: Keseimbangan antara bahan cokelat (karbon) dan bahan hijau (nitrogen) dengan rasio ~2:1 adalah kunci utama komposter sehat.",
        'fan_action' => false,
        'mixer_action' => false,
        'fan_duration' => 0,
        'mixer_duration' => 0,
        'should_notify' => false,
    ];
}


function getStatusState(PDO $pdo): array
{
    ensureStatusStabilitySchema($pdo);
    $stmt = $pdo->query('SELECT * FROM compost_status_state WHERE id_state = 1 LIMIT 1');
    $state = $stmt->fetch();
    return $state ?: [
        'stable_status' => null,
        'candidate_status' => null,
        'candidate_count' => 0,
        'candidate_first_seen' => null,
        'last_temperature_avg' => null,
        'last_moisture_avg' => null,
    ];
}

function updateStatusState(PDO $pdo, ?string $stableStatus, ?string $candidateStatus, int $candidateCount, float $avgTemperature, float $avgMoisture): void
{
    ensureStatusStabilitySchema($pdo);
    $candidateFirstSeenSql = $candidateStatus === null ? 'NULL' : 'COALESCE(candidate_first_seen, NOW())';

    $stmt = $pdo->prepare("UPDATE compost_status_state
        SET stable_status = ?,
            candidate_status = ?,
            candidate_count = ?,
            candidate_first_seen = {$candidateFirstSeenSql},
            last_temperature_avg = ?,
            last_moisture_avg = ?
        WHERE id_state = 1");
    $stmt->execute([$stableStatus, $candidateStatus, $candidateCount, $avgTemperature, $avgMoisture]);
}

function shouldKeepStatusByHysteresis(string $stableStatus, float $temperature, float $moisture): bool
{
    // Batas keluar dibuat lebih longgar daripada batas masuk.
    // Contoh: status panas masuk di >=55°C, tetapi baru dilepas jika suhu turun di bawah 53°C.
    switch ($stableStatus) {
        case 'Bahaya Suhu Tinggi dan Kering':
            return $temperature >= 63 && $moisture < 42;
        case 'Bahaya Suhu Tinggi dan Basah':
            return $temperature >= 63 && $moisture > 63;
        case 'Bahaya Suhu Tinggi':
            return $temperature >= 63;
        case 'Panas dan Kering':
            return $temperature >= 53 && $moisture < 42;
        case 'Panas dan Basah':
        case 'Panas dan Terlalu Basah':
            return $temperature >= 53 && $moisture > 63;
        case 'Sangat Basah':
            return $moisture >= 73;
        case 'Terlalu Basah':
            return $moisture > 63 && $moisture < 75;
        case 'Sangat Kering':
            return $moisture < 37;
        case 'Kering':
            return $moisture >= 35 && $moisture < 42;
        case 'Suhu Tinggi Terkendali':
            return $temperature >= 53 && $temperature < 65 && $moisture >= 38 && $moisture <= 67;
        case 'Proses Aktif Normal':
            return $temperature >= 33 && $temperature < 57 && $moisture >= 38 && $moisture <= 67;
        case 'Suhu Rendah / Stabil':
            return $temperature < 37 && $moisture >= 38 && $moisture <= 67;
        case 'Perlu Pemantauan':
            return false;
        case 'Sensor Error':
            return false;
        default:
            return false;
    }
}

function buildEvaluationForStatus(string $status, float $temperature, float $moisture): array
{
    $evaluation = evaluateCondition($temperature, $moisture);
    if ($evaluation['status'] === $status) {
        return $evaluation;
    }

    // Ambil rekomendasi dan aksi asli dari rule status tersebut dengan memakai titik aman di dalam rentangnya.
    $samplePoints = [
        'Sensor Error' => [999, 999],
        'Bahaya Suhu Tinggi dan Kering' => [66, 35],
        'Bahaya Suhu Tinggi dan Basah' => [66, 70],
        'Bahaya Suhu Tinggi' => [66, 50],
        'Panas dan Kering' => [56, 38],
        'Panas dan Basah' => [56, 70],
        'Panas dan Terlalu Basah' => [56, 70],
        'Sangat Basah' => [45, 76],
        'Sangat Kering' => [45, 34],
        'Kering' => [45, 38],
        'Terlalu Basah' => [45, 70],
        'Suhu Tinggi Terkendali' => [56, 50],
        'Proses Aktif Normal' => [45, 50],
        'Suhu Rendah / Stabil' => [30, 50],
        'Perlu Pemantauan' => [45, 30],
    ];

    if (!isset($samplePoints[$status])) {
        return $evaluation;
    }

    [$sampleTemperature, $sampleMoisture] = $samplePoints[$status];
    return evaluateCondition((float)$sampleTemperature, (float)$sampleMoisture);
}

function evaluateStableCondition(PDO $pdo, float $temperature, float $moisture, int $requiredConsistentReads = 3): array
{
    $requiredConsistentReads = max(1, min(10, $requiredConsistentReads));
    $rawEvaluation = evaluateCondition($temperature, $moisture);
    $rawStatus = $rawEvaluation['status'];
    $state = getStatusState($pdo);
    $previousStableStatus = $state['stable_status'] ?: null;

    if ($previousStableStatus === null) {
        updateStatusState($pdo, $rawStatus, null, 0, $temperature, $moisture);
        $rawEvaluation['stability'] = [
            'raw_status' => $rawStatus,
            'stable_status' => $rawStatus,
            'previous_stable_status' => null,
            'candidate_status' => null,
            'candidate_count' => 0,
            'required_consistent_reads' => $requiredConsistentReads,
            'hysteresis_active' => false,
            'debounce_active' => false,
            'status_changed' => true,
        ];
        return $rawEvaluation;
    }

    if ($rawStatus === $previousStableStatus) {
        updateStatusState($pdo, $previousStableStatus, null, 0, $temperature, $moisture);
        $rawEvaluation['stability'] = [
            'raw_status' => $rawStatus,
            'stable_status' => $previousStableStatus,
            'previous_stable_status' => $previousStableStatus,
            'candidate_status' => null,
            'candidate_count' => 0,
            'required_consistent_reads' => $requiredConsistentReads,
            'hysteresis_active' => false,
            'debounce_active' => false,
            'status_changed' => false,
        ];
        return $rawEvaluation;
    }

    if (shouldKeepStatusByHysteresis($previousStableStatus, $temperature, $moisture)) {
        $evaluation = buildEvaluationForStatus($previousStableStatus, $temperature, $moisture);
        updateStatusState($pdo, $previousStableStatus, null, 0, $temperature, $moisture);
        $evaluation['stability'] = [
            'raw_status' => $rawStatus,
            'stable_status' => $previousStableStatus,
            'previous_stable_status' => $previousStableStatus,
            'candidate_status' => null,
            'candidate_count' => 0,
            'required_consistent_reads' => $requiredConsistentReads,
            'hysteresis_active' => true,
            'debounce_active' => false,
            'status_changed' => false,
        ];
        return $evaluation;
    }

    $candidateStatus = $state['candidate_status'] ?: null;
    $candidateCount = (int)($state['candidate_count'] ?? 0);

    if ($candidateStatus === $rawStatus) {
        $candidateCount++;
    } else {
        $candidateStatus = $rawStatus;
        $candidateCount = 1;
    }

    if ($candidateCount >= $requiredConsistentReads) {
        updateStatusState($pdo, $rawStatus, null, 0, $temperature, $moisture);
        $rawEvaluation['stability'] = [
            'raw_status' => $rawStatus,
            'stable_status' => $rawStatus,
            'previous_stable_status' => $previousStableStatus,
            'candidate_status' => null,
            'candidate_count' => $candidateCount,
            'required_consistent_reads' => $requiredConsistentReads,
            'hysteresis_active' => false,
            'debounce_active' => false,
            'status_changed' => true,
        ];
        return $rawEvaluation;
    }

    $evaluation = buildEvaluationForStatus($previousStableStatus, $temperature, $moisture);
    updateStatusState($pdo, $previousStableStatus, $candidateStatus, $candidateCount, $temperature, $moisture);
    $evaluation['stability'] = [
        'raw_status' => $rawStatus,
        'stable_status' => $previousStableStatus,
        'previous_stable_status' => $previousStableStatus,
        'candidate_status' => $candidateStatus,
        'candidate_count' => $candidateCount,
        'required_consistent_reads' => $requiredConsistentReads,
        'hysteresis_active' => false,
        'debounce_active' => true,
        'status_changed' => false,
    ];
    return $evaluation;
}

function getLatestRealtimeSensor(PDO $pdo)
{
    ensureSensorDataSchema($pdo);
    return $pdo->query("SELECT *, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds
        FROM sensor_data
        WHERE data_source = 'sensor_device'
        ORDER BY created_at DESC, id_data DESC
        LIMIT 1")->fetch();
}

function getAverageSensor(PDO $pdo, int $limit = 5): array
{
    ensureSensorDataSchema($pdo);
    $limit = max(1, $limit);
    $stmt = $pdo->query("SELECT suhu, kelembaban FROM sensor_data
        WHERE data_source = 'sensor_device'
        ORDER BY id_data DESC LIMIT {$limit}");
    $rows = $stmt->fetchAll();

    if (!$rows) {
        return ['suhu' => null, 'kelembaban' => null, 'jumlah_data' => 0];
    }

    $totalSuhu = 0.0;
    $totalKelembaban = 0.0;
    foreach ($rows as $row) {
        $totalSuhu += (float) $row['suhu'];
        $totalKelembaban += (float) $row['kelembaban'];
    }

    return [
        'suhu' => round($totalSuhu / count($rows), 2),
        'kelembaban' => round($totalKelembaban / count($rows), 2),
        'jumlah_data' => count($rows),
    ];
}

function getAverageSensorWithCurrent(PDO $pdo, float $currentTemperature, float $currentMoisture, int $previousLimit = 4): array
{
    ensureSensorDataSchema($pdo);
    $previousLimit = max(0, $previousLimit);
    $rows = [];

    if ($previousLimit > 0) {
        $stmt = $pdo->query("SELECT suhu, kelembaban FROM sensor_data
            WHERE data_source = 'sensor_device'
            ORDER BY id_data DESC LIMIT {$previousLimit}");
        $rows = $stmt->fetchAll();
    }

    $totalSuhu = $currentTemperature;
    $totalKelembaban = $currentMoisture;
    foreach ($rows as $row) {
        $totalSuhu += (float) $row['suhu'];
        $totalKelembaban += (float) $row['kelembaban'];
    }

    $count = count($rows) + 1;
    return [
        'suhu' => round($totalSuhu / $count, 2),
        'kelembaban' => round($totalKelembaban / $count, 2),
        'jumlah_data' => $count,
    ];
}


function ensureCompostProcessSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS compost_process (
        id_process INT AUTO_INCREMENT PRIMARY KEY,
        started_at DATETIME NOT NULL,
        completed_at DATETIME NULL,
        status ENUM('aktif','selesai') DEFAULT 'aktif',
        maturity_status VARCHAR(80) NOT NULL DEFAULT 'berjalan',
        next_check_at DATETIME NULL,
        note TEXT NULL,
        completed_note TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try { ensureColumn($pdo, 'compost_process', 'completed_at', 'DATETIME NULL AFTER started_at'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'compost_process', 'maturity_status', "VARCHAR(80) NOT NULL DEFAULT 'berjalan' AFTER status"); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'compost_process', 'next_check_at', 'DATETIME NULL AFTER maturity_status'); } catch (Throwable $e) {}
    try { ensureColumn($pdo, 'compost_process', 'completed_note', 'TEXT NULL AFTER note'); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX idx_compost_status_started ON compost_process (status, started_at)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX idx_compost_next_check ON compost_process (status, next_check_at)"); } catch (Throwable $e) {}
}

function ensureMaturityChecksSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS maturity_checks (
        id_check INT AUTO_INCREMENT PRIMARY KEY,
        id_process INT NULL,
        warna_gelap TINYINT(1) DEFAULT 0,
        bau_tanah TINYINT(1) DEFAULT 0,
        tekstur_gembur TINYINT(1) DEFAULT 0,
        suhu_tidak_panas TINYINT(1) DEFAULT 0,
        bahan_sulit_dikenali TINYINT(1) DEFAULT 0,
        tidak_berlendir TINYINT(1) DEFAULT 0,
        score INT DEFAULT 0,
        hasil VARCHAR(80) NOT NULL,
        catatan TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_process_created (id_process, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function getDefaultStageNote(int $stageId, string $status = 'selesai'): string
{
    $notes = [
        1 => [
            'sedang'   => 'Tahap 1: Pemilahan sampah hijau (N) dan cokelat (C) rasio 2:1 sedang dilakukan. Pastikan bebas benda keras/logam agar pisau pencacah Ruang 1 aman.',
            'selesai'  => 'Tahap 1: Pemilahan selesai. Bahan organik berimbang siap dimasukkan ke corong mesin pencacah Ruang 1.',
            'belum'    => 'Tahap 1: Pemilahan sampah organik belum dilakukan.',
            'dilewati' => 'Tahap 1: Dilewati karena bahan sudah dipilah dan terbebas dari benda keras.',
        ],
        2 => [
            'sedang'   => 'Tahap 2: Pencacahan di Ruang 1 (atas) sedang berlangsung. Mesin mencacah bahan 1–3 cm dan jatuh otomatis ke Ruang 2 di bawahnya.',
            'selesai'  => 'Tahap 2: Pencacahan selesai. Seluruh cacahan telah turun dan terkumpul di dasar Ruang 2 pengomposan.',
            'belum'    => 'Tahap 2: Pencacahan pada Ruang 1 atas belum dilakukan.',
            'dilewati' => 'Tahap 2: Dilewati karena bahan sudah dalam bentuk cacahan halus.',
        ],
        3 => [
            'sedang'   => 'Tahap 3: Inisiasi Ruang 2 sedang berlangsung. Pintu akrilik dibuka, EM4 disemprotkan, pengaduk motor DC dinyalakan sebentar, dan uji kepal dilakukan.',
            'selesai'  => 'Tahap 3: Inisiasi selesai. Media lembap 50–60%, tuas motor DC telah meratakan bioaktivator, dan pintu akrilik dikunci rapat.',
            'belum'    => 'Tahap 3: Inisiasi bioaktivator di Ruang 2 belum dilakukan.',
            'dilewati' => 'Tahap 3: Dilewati.',
        ],
        4 => [
            'sedang'   => 'Tahap 4: Dekomposisi termofilik aktif (45°C–60°C) di Ruang 2. Pantau grafik suhu dan amati media dari balik pintu akrilik transparan tanpa membuka pintu.',
            'selesai'  => 'Tahap 4: Fase termofilik tercapai. Suhu sempat melonjak di atas 50°C mematikan patogen dan bibit gulma.',
            'belum'    => 'Tahap 4: Dekomposisi aktif termofilik belum dimulai.',
            'dilewati' => 'Tahap 4: Dilewati.',
        ],
        5 => [
            'sedang'   => 'Tahap 5: Pemeliharaan rutin di Ruang 2 sedang berjalan. Lakukan pengadukan via tuas motor DC (2–3 hari sekali) dan nyalakan kipas exhaust bila perlu aerasi.',
            'selesai'  => 'Tahap 5: Pemeliharaan rutin selesai. Aerasi terjaga, media homogen, dan proses perombakan organik tuntas.',
            'belum'    => 'Tahap 5: Pemeliharaan rutin dan pengadukan belum dilakukan.',
            'dilewati' => 'Tahap 5: Dilewati.',
        ],
        6 => [
            'sedang'   => 'Tahap 6: Stabilisasi & curing di Ruang 2 sedang berjalan. Suhu melandai ke 28°C–32°C. Dilarang mencacah sampah baru dari Ruang 1.',
            'selesai'  => 'Tahap 6: Stabilisasi selesai. Suhu stabil dingin mendekati suhu ruang, media remah dan berwarna cokelat kehitaman.',
            'belum'    => 'Tahap 6: Stabilisasi belum dimulai.',
            'dilewati' => 'Tahap 6: Dilewati.',
        ],
        7 => [
            'sedang'   => 'Tahap 7: Uji fisik kematangan kompos sedang dilakukan. Buka pintu akrilik Ruang 2, ambil sampel, dan isi checklist 6 parameter fisik di web.',
            'selesai'  => 'Tahap 7: Uji kematangan fisik selesai. Seluruh 6 parameter fisik terverifikasi matang sesuai standar SNI 19-7030-2004.',
            'belum'    => 'Tahap 7: Pengujian kematangan fisik belum dilakukan.',
            'dilewati' => 'Tahap 7: Dilewati.',
        ],
        8 => [
            'sedang'   => 'Tahap 8: Pemanenan via pintu akrilik Ruang 2 sedang dilakukan. Keluarkan kompos dengan sekop, ayak mesh 3–5 mm, dan simpan sisa serat kasar sebagai starter.',
            'selesai'  => 'Tahap 8: Kompos berhasil dipanen dan diayak halus. Siap diaplikasikan ke tanaman atau disimpan.',
            'belum'    => 'Tahap 8: Pemanenan belum dilakukan.',
            'dilewati' => 'Tahap 8: Dilewati.',
        ],
    ];

    return $notes[$stageId][$status] ?? 'Tahapan kompos diperbarui oleh pengguna.';
}

function syncDefaultStageNotes(PDO $pdo): void
{
    for ($stageId = 1; $stageId <= 8; $stageId++) {
        foreach (['belum', 'sedang', 'selesai', 'dilewati'] as $status) {
            $note = getDefaultStageNote($stageId, $status);
            $stmt = $pdo->prepare("UPDATE user_stage_progress SET note = ? WHERE id_stage = ? AND status = ? AND (note IS NULL OR TRIM(note) = '')");
            $stmt->execute([$note, $stageId, $status]);
        }
    }
}

function setStageProgress(PDO $pdo, int $stageId, string $status, ?string $note = null): void
{
    if (!in_array($status, ['belum', 'sedang', 'selesai', 'dilewati'], true)) {
        $status = 'belum';
    }

    $note = $note ?: getDefaultStageNote($stageId, $status);
    $timeExpr = ($status === 'belum') ? 'NULL' : 'NOW()';
    $stmt = $pdo->prepare("INSERT INTO user_stage_progress (id_stage, status, note, updated_at)
        VALUES (?, ?, ?, {$timeExpr})
        ON DUPLICATE KEY UPDATE status = VALUES(status), note = VALUES(note), updated_at = {$timeExpr}");
    $stmt->execute([$stageId, $status, $note]);
}

/**
 * Menyelesaikan tahap aktif saat ini dan otomatis memajukan alur ke tahap berikutnya (sekuensial).
 * Tahap sebelumnya yang sudah selesai tetap 'selesai' dan tidak mundur.
 */
function advanceStage(PDO $pdo, int $currentStageId, ?string $customNote = null): array
{
    if ($currentStageId < 1 || $currentStageId > 8) {
        throw new InvalidArgumentException('ID tahap tidak valid.');
    }

    $stmt = $pdo->prepare('SELECT urutan, nama_tahap FROM process_stages WHERE id_stage = ?');
    $stmt->execute([$currentStageId]);
    $currentStage = $stmt->fetch();
    if (!$currentStage) {
        throw new RuntimeException('Tahap tidak ditemukan di database.');
    }

    $pdo->beginTransaction();
    try {
        $noteSelesai = $customNote ?: getDefaultStageNote($currentStageId, 'selesai');
        setStageProgress($pdo, $currentStageId, 'selesai', $noteSelesai);

        $nextStageId = $currentStageId + 1;
        $nextStageName = '';

        if ($nextStageId <= 8) {
            $stmtNext = $pdo->prepare('SELECT nama_tahap FROM process_stages WHERE id_stage = ?');
            $stmtNext->execute([$nextStageId]);
            $nextStageRow = $stmtNext->fetch();
            $nextStageName = $nextStageRow ? $nextStageRow['nama_tahap'] : "Tahap {$nextStageId}";

            setStageProgress($pdo, $nextStageId, 'sedang', getDefaultStageNote($nextStageId, 'sedang'));

            $logMessage = "Tahap {$currentStageId} ({$currentStage['nama_tahap']}) telah diselesaikan. Alur berlanjut ke Tahap {$nextStageId} ({$nextStageName}).";
        } else {
            $logMessage = "Seluruh 8 tahapan pengomposan telah selesai dengan sukses! Kompos siap dipanen dan digunakan.";
            try {
                $pdo->exec("UPDATE compost_process SET status = 'selesai', maturity_status = 'Kompos Matang', completed_at = NOW() WHERE status = 'aktif'");
            } catch (Throwable $e) {}
        }

        $logStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, 0)');
        $logStmt->execute(['tahapan', 'progress', $logMessage]);

        $pdo->commit();

        return [
            'success'       => true,
            'message'       => $logMessage,
            'current_stage' => $currentStageId,
            'next_stage'    => $nextStageId <= 8 ? $nextStageId : null,
            'is_all_done'   => $nextStageId > 8,
        ];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Mencatat aktivitas manual berulang pada suatu tahapan (misal: pengadukan berkala, cek fisik)
 * tanpa mengubah nomor tahapan sekuensial yang sedang aktif.
 */
function logStageAction(PDO $pdo, int $stageId, string $actionName, ?string $note = null): array
{
    $stmt = $pdo->prepare('SELECT nama_tahap FROM process_stages WHERE id_stage = ?');
    $stmt->execute([$stageId]);
    $stage = $stmt->fetch();
    $stageName = $stage ? $stage['nama_tahap'] : "Tahap {$stageId}";

    $detail = $note ? " - {$note}" : '';
    $logMessage = "Aktivitas Manual: {$actionName} pada Tahap {$stageId} ({$stageName}){$detail}.";

    $logStmt = $pdo->prepare('INSERT INTO notification_log (jenis, status_kondisi, pesan, telegram_sent) VALUES (?, ?, ?, 0)');
    $logStmt->execute(['tahapan', 'manual_action', $logMessage]);

    return [
        'success' => true,
        'message' => "Aktivitas '{$actionName}' berhasil dicatat ke riwayat.",
    ];
}

function resetStageProgressForNewProcess(PDO $pdo): void
{
    setStageProgress($pdo, 1, 'sedang', getDefaultStageNote(1, 'sedang'));
    for ($i = 2; $i <= 8; $i++) {
        setStageProgress($pdo, $i, 'belum', getDefaultStageNote($i, 'belum'));
    }
}

function initializeNextMaturityCheckSchedule(PDO $pdo): void
{
    // Jika proses aktif belum memiliki jadwal cek, jadwalkan pengecekan awal pada hari ke-21.
    try {
        $pdo->exec("UPDATE compost_process
            SET next_check_at = DATE_ADD(started_at, INTERVAL 21 DAY),
                maturity_status = IF(maturity_status = '' OR maturity_status IS NULL, 'berjalan', maturity_status)
            WHERE status = 'aktif' AND next_check_at IS NULL");
    } catch (Throwable $e) {}
}

function updateNextMaturityReminder(PDO $pdo, int $processId, int $days = 3): void
{
    $days = max(1, $days);
    $stmt = $pdo->prepare("UPDATE compost_process
        SET next_check_at = DATE_ADD(NOW(), INTERVAL {$days} DAY),
            maturity_status = 'Belum Matang',
            updated_at = NOW()
        WHERE id_process = ? AND status = 'aktif'");
    $stmt->execute([$processId]);
}

function markCompostProcessCompleted(PDO $pdo, int $processId, string $note = ''): void
{
    $completedNote = $note !== '' ? $note : 'Kompos dinyatakan matang berdasarkan hasil checklist fisik pada dashboard.';
    $stmt = $pdo->prepare("UPDATE compost_process
        SET status = 'selesai',
            completed_at = COALESCE(completed_at, NOW()),
            maturity_status = 'Kompos Matang',
            next_check_at = NULL,
            completed_note = ?,
            updated_at = NOW()
        WHERE id_process = ?");
    $stmt->execute([$completedNote, $processId]);

    setStageProgress($pdo, 6, 'selesai', 'Tahap stabilisasi dan pematangan telah selesai.');
    setStageProgress($pdo, 7, 'selesai', 'Tahap uji kematangan telah diverifikasi matang melalui checklist fisik.');
    setStageProgress($pdo, 8, 'sedang', 'Kompos terbukti matang. Lanjutkan ke tahap pemanenan dan pengayakan.');
}

function syncCompletedProcessesFromMaturityChecks(PDO $pdo): void
{
    // Sinkronisasi untuk database lama: jika ada proses aktif yang sudah pernah memiliki checklist 6/6,
    // status proses ikut diselesaikan agar kartu kesiapan, umur proses, dan riwayat tahapan sinkron.
    try {
        $stmt = $pdo->query("SELECT p.id_process, mc.catatan
            FROM compost_process p
            JOIN (
                SELECT id_process, MAX(id_check) AS latest_id
                FROM maturity_checks
                WHERE id_process IS NOT NULL
                GROUP BY id_process
            ) x ON x.id_process = p.id_process
            JOIN maturity_checks mc ON mc.id_check = x.latest_id
            WHERE p.status = 'aktif' AND mc.score >= 6");
        foreach ($stmt->fetchAll() as $row) {
            markCompostProcessCompleted($pdo, (int)$row['id_process'], (string)($row['catatan'] ?? ''));
        }
    } catch (Throwable $e) {}
}

function getDisplayCompostProcess(PDO $pdo): ?array
{
    $active = getActiveCompostProcess($pdo);
    if ($active) return $active;

    $stmt = $pdo->query("SELECT * FROM compost_process
        ORDER BY COALESCE(completed_at, updated_at, started_at) DESC, id_process DESC
        LIMIT 1");
    $process = $stmt->fetch();
    return $process ?: null;
}

function formatNextCheckText(?string $dateTime): string
{
    if (!$dateTime) return '-';
    return formatDateTimeReadable($dateTime) . ' WITA';
}

function getActiveCompostProcess(PDO $pdo): ?array
{
    $stmt = $pdo->query("SELECT * FROM compost_process WHERE status = 'aktif' ORDER BY started_at DESC, id_process DESC LIMIT 1");
    $process = $stmt->fetch();
    return $process ?: null;
}

function getCompostAgeDays(?array $process): int
{
    if (!$process || empty($process['started_at'])) {
        return 0;
    }

    try {
        $timezone = new DateTimeZone('Asia/Makassar');
        $start = new DateTime((string)$process['started_at'], $timezone);

        // Jika proses sudah selesai, umur proses dihentikan pada tanggal kompos matang.
        if (($process['status'] ?? '') === 'selesai') {
            $endValue = $process['completed_at'] ?? $process['updated_at'] ?? null;
            $end = $endValue ? new DateTime((string)$endValue, $timezone) : new DateTime('now', $timezone);
        } else {
            $end = new DateTime('now', $timezone);
        }

        $startDate = new DateTime($start->format('Y-m-d') . ' 00:00:00', $timezone);
        $endDate = new DateTime($end->format('Y-m-d') . ' 00:00:00', $timezone);

        return max(0, (int) $startDate->diff($endDate)->format('%a'));
    } catch (Throwable $e) {
        return 0;
    }
}

function getLatestMaturityCheck(PDO $pdo, ?int $processId = null): ?array
{
    if ($processId) {
        $stmt = $pdo->prepare('SELECT * FROM maturity_checks WHERE id_process = ? ORDER BY id_check DESC LIMIT 1');
        $stmt->execute([$processId]);
    } else {
        $stmt = $pdo->query('SELECT * FROM maturity_checks ORDER BY id_check DESC LIMIT 1');
    }

    $check = $stmt->fetch();
    return $check ?: null;
}

function getMaturityStatus(int $ageDays, ?float $avgTemperature, ?float $avgMoisture, int $checklistScore = 0, ?array $process = null, ?array $latestCheck = null): array
{
    $processStatus = (string)($process['status'] ?? '');
    $processMaturityStatus = (string)($process['maturity_status'] ?? '');
    $nextCheckAt = $process['next_check_at'] ?? null;
    $latestScore = $latestCheck ? (int)($latestCheck['score'] ?? $checklistScore) : $checklistScore;

    if (!$process) {
        return [
            'status' => 'Belum Dimulai',
            'level' => 'muted',
            'illustration' => 'basket',
            'message' => 'Tekan tombol mulai proses setelah bahan kompos masuk ke alat.',
            'notify' => false,
            'next_check_at' => null,
            'is_finished' => false,
        ];
    }

    if ($processStatus === 'selesai' || strcasecmp($processMaturityStatus, 'Kompos Matang') === 0 || $latestScore >= 6) {
        return [
            'status' => 'Kompos Matang',
            'level' => 'success',
            'illustration' => 'success',
            'message' => 'Kompos sudah diverifikasi matang melalui checklist fisik. Perhitungan umur proses dihentikan dan proses baru hanya dimulai melalui tombol hari ke-0.',
            'notify' => false,
            'next_check_at' => null,
            'is_finished' => true,
        ];
    }

    if ($ageDays <= 0) {
        return [
            'status' => 'Proses Baru Dimulai',
            'level' => 'info',
            'illustration' => 'sprout',
            'message' => 'Hitungan proses sudah dimulai dari hari ke-0. Lanjutkan monitoring suhu dan kelembaban.',
            'notify' => false,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    if ($avgTemperature === null || $avgMoisture === null) {
        return [
            'status' => 'Menunggu Data Sensor',
            'level' => 'info',
            'illustration' => 'telemetry',
            'message' => 'Proses sudah dimulai, tetapi data sensor belum cukup untuk mengevaluasi kondisi kompos.',
            'notify' => false,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    if (!isSensorValid($avgTemperature, $avgMoisture)) {
        return [
            'status' => 'Sensor Perlu Dicek',
            'level' => 'danger',
            'illustration' => 'warning',
            'message' => 'Data sensor tidak valid. Perbaiki pembacaan sensor sebelum menyimpulkan kondisi kompos.',
            'notify' => true,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    if ($ageDays < 4) {
        return [
            'status' => 'Proses Awal',
            'level' => 'info',
            'illustration' => 'sprout',
            'message' => 'Kompos berada pada tahap awal. Sistem tetap membaca suhu dan kelembaban secara berkala.',
            'notify' => false,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    if ($ageDays >= 4 && $ageDays < 14) {
        return [
            'status' => 'Proses Aktif',
            'level' => 'info',
            'illustration' => 'heat',
            'message' => 'Kompos berada pada fase penguraian aktif. Pantau kelembaban, aerasi, dan pengadukan secara berkala.',
            'notify' => false,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    if ($ageDays >= 14 && $ageDays < 21) {
        return [
            'status' => 'Menuju Pematangan',
            'level' => 'warning',
            'illustration' => 'curing',
            'message' => 'Kompos mulai memasuki tahap pematangan. Notifikasi pengecekan kematangan pertama akan dikirim saat umur proses mencapai hari ke-21.',
            'notify' => false,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    $now = new DateTime('now', new DateTimeZone('Asia/Makassar'));
    $next = null;
    if ($nextCheckAt) {
        try { $next = new DateTime((string)$nextCheckAt, new DateTimeZone('Asia/Makassar')); } catch (Throwable $e) { $next = null; }
    }

    if ($ageDays >= 21) {
        // Evaluasi jika pengguna sudah pernah mengisi checklist tetapi skor belum penuh (< 6)
        if ($latestCheck && $latestScore < 6) {
            if ($next && $now < $next) {
                return [
                    'status' => 'Belum Siap Digunakan',
                    'level' => 'warning',
                    'illustration' => 'warning',
                    'message' => 'Hasil checklist terakhir (skor ' . $latestScore . '/6) menunjukkan kompos belum matang. Monitoring suhu dan kelembaban tetap berjalan (tidak diulang ke hari ke-0). Pengecekan ulang dijadwalkan pada ' . formatNextCheckText($nextCheckAt) . '.',
                    'notify' => false,
                    'next_check_at' => $nextCheckAt,
                    'is_finished' => false,
                ];
            }

            return [
                'status' => 'Waktunya Cek Ulang Kematangan',
                'level' => 'warning',
                'illustration' => 'inspect',
                'message' => 'Sudah 3 hari atau lebih sejak pengecekan terakhir yang belum matang (skor ' . $latestScore . '/6). Silakan lakukan checklist ulang fisik kompos di bawah.',
                'notify' => true,
                'next_check_at' => $nextCheckAt,
                'is_finished' => false,
            ];
        }

        // Evaluasi awal saat proses mencapai hari ke-21 tanpa catatan checklist
        $isWaitingReminder = ($next && $now < $next);
        return [
            'status' => 'Waktunya Cek Kematangan',
            'level' => 'warning',
            'illustration' => 'inspect',
            'message' => 'Proses pengomposan sudah memasuki hari ke-' . $ageDays . ' (mencapai 21 hari). Silakan lakukan pengecekan fisik melalui formulir checklist 6 tanda kematangan di bawah.',
            'notify' => !$isWaitingReminder,
            'next_check_at' => $nextCheckAt,
            'is_finished' => false,
        ];
    }

    return [
        'status' => 'Lanjutkan Pemantauan',
        'level' => 'info',
        'illustration' => 'metric',
        'message' => 'Data belum cukup untuk menentukan indikasi kematangan.',
        'notify' => false,
        'next_check_at' => $nextCheckAt,
        'is_finished' => false,
    ];
}

function getMaturityCheckResult(int $score): array
{
    if ($score >= 6) {
        return [
            'hasil' => 'Kompos Matang',
            'message' => 'Semua tanda fisik terpenuhi. Kompos dapat dinyatakan matang dan siap dipanen/digunakan.'
        ];
    }

    return [
        'hasil' => 'Lanjutkan Monitoring',
        'message' => 'Belum semua tanda fisik terpenuhi. Lanjutkan monitoring beberapa hari lagi, jaga kelembaban dan suhu tetap stabil, lalu lakukan cek kematangan ulang.'
    ];
}

function getAutoActionByStatus(string $status): array
{
    $actions = [
        'Bahaya Suhu Tinggi dan Kering' => [
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Bahaya Suhu Tinggi dan Basah' => [
            ['device' => 'kipas', 'duration' => 300],
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Bahaya Suhu Tinggi' => [
            ['device' => 'kipas', 'duration' => 300],
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Panas dan Basah' => [
            ['device' => 'kipas', 'duration' => 300],
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Panas dan Terlalu Basah' => [
            ['device' => 'kipas', 'duration' => 300],
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Sangat Basah' => [
            ['device' => 'kipas', 'duration' => 300],
            ['device' => 'pengaduk', 'duration' => 30],
        ],
        'Terlalu Basah' => [
            ['device' => 'kipas', 'duration' => 180],
            ['device' => 'pengaduk', 'duration' => 20],
        ],
        'Suhu Tinggi Terkendali' => [
            ['device' => 'kipas', 'duration' => 60],
        ],
        'Panas dan Kering' => [
            ['device' => 'pengaduk', 'duration' => 20],
        ],
        'Sangat Kering' => [
            ['device' => 'pengaduk', 'duration' => 20],
        ],
        'Kering' => [
            ['device' => 'pengaduk', 'duration' => 15],
        ],
    ];

    return $actions[$status] ?? [];
}


function getLatestActiveCommandByDevice(PDO $pdo, string $device): ?array
{
    expireStaleControlCommands($pdo);
    $stmt = $pdo->prepare("SELECT * FROM control_command WHERE device = ? AND status IN ('pending','running') ORDER BY id_command DESC LIMIT 1");
    $stmt->execute([$device]);
    $row = $stmt->fetch();
    return $row ?: null;
}


function expireStaleControlCommands(PDO $pdo): void
{
    // Pengaman sisi server: membersihkan perintah yang menggantung saat alat mati, listrik putus, atau jaringan terputus.
    // Tidak menyalakan/mematikan alat secara langsung; hanya mengubah status database agar dashboard tidak terkunci.
    try {
        $pdo->exec("UPDATE control_command
            SET status = 'failed',
                finished_at = NOW(),
                stopped_at = NOW(),
                executed_at = NOW(),
                runtime_seconds = 0,
                esp_message = 'TIMEOUT: Alat tidak mengambil perintah. Kemungkinan listrik/jaringan terputus.'
            WHERE status = 'pending'
              AND TIMESTAMPDIFF(SECOND, created_at, NOW()) > 120");

        $pdo->exec("UPDATE control_command
            SET status = 'failed',
                finished_at = NOW(),
                stopped_at = NOW(),
                executed_at = NOW(),
                runtime_seconds = GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW())),
                esp_message = 'TIMEOUT: Alat tidak mengirim status selesai. Periksa alat fisik sebelum menyalakan lagi.'
            WHERE status = 'running'
              AND started_at IS NOT NULL
              AND TIMESTAMPDIFF(SECOND, started_at, NOW()) > (duration + 60)");
    } catch (Throwable $e) {
        // Jika database hosting menolak fungsi waktu tertentu, abaikan agar halaman tetap bisa dibuka.
    }
}

function hasActiveCommand(PDO $pdo): bool
{
    expireStaleControlCommands($pdo);
    $stmt = $pdo->query("SELECT COUNT(*) FROM control_command WHERE status IN ('pending', 'running')");
    return (int)$stmt->fetchColumn() > 0;
}


function getEspConnectionState(PDO $pdo): array
{
    ensureDeviceStatusSchema($pdo);

    try {
        $latest = $pdo->query('SELECT last_seen, ip_address, local_ip, wifi_ssid, firmware, message, TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age_seconds FROM device_status WHERE id_device = 1 LIMIT 1')->fetch();
    } catch (Throwable $e) {
        $latest = false;
    }

    // Fallback untuk database lama: kalau belum ada heartbeat, status masih bisa memakai sensor terakhir.
    if (!$latest) {
        try {
            $latestSensor = $pdo->query("SELECT created_at AS last_seen, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds FROM sensor_data WHERE data_source = 'sensor_device' ORDER BY created_at DESC, id_data DESC LIMIT 1")->fetch();
        } catch (Throwable $e) {
            $latestSensor = false;
        }
        if ($latestSensor) {
            $latest = $latestSensor;
            $latest['message'] = 'fallback_sensor_data';
        }
    }

    if (!$latest) {
        return [
            'status' => 'no_data',
            'label' => 'Belum Ada Data',
            'class' => 'warning',
            'age_seconds' => null,
            'last_seen' => null,
            'is_online' => false,
        ];
    }

    $age = max(0, (int)($latest['age_seconds'] ?? 999999));
    if ($age <= 60) {
        $status = 'online';
        $label = 'Alat Online';
        $class = 'success';
        $isOnline = true;
    } elseif ($age <= 180) {
        $status = 'delayed';
        $label = 'Sinyal Alat Terlambat';
        $class = 'warning';
        $isOnline = false;
    } else {
        $status = 'offline';
        $label = 'Alat Offline';
        $class = 'danger';
        $isOnline = false;
    }

    return [
        'status' => $status,
        'label' => $label,
        'class' => $class,
        'age_seconds' => $age,
        'last_seen' => $latest['last_seen'] ?? null,
        'is_online' => $isOnline,
        'ip_address' => $latest['ip_address'] ?? null,
        'local_ip' => $latest['local_ip'] ?? null,
        'wifi_ssid' => $latest['wifi_ssid'] ?? null,
        'firmware' => $latest['firmware'] ?? null,
        'message' => $latest['message'] ?? null,
    ];
}

function isEspOnline(PDO $pdo): bool
{
    $state = getEspConnectionState($pdo);
    return !empty($state['is_online']);
}

function wasAutoActionRecentlyExecuted(PDO $pdo, int $cooldownSeconds = 900): bool
{
    $stmt = $pdo->query("SELECT created_at FROM control_command WHERE esp_message LIKE 'AUTO_FAILSAFE:%' ORDER BY id_command DESC LIMIT 1");
    $last = $stmt->fetchColumn();
    if (!$last) return false;
    return (time() - strtotime($last)) < $cooldownSeconds;
}

function wasManualActionRecentlyExecuted(PDO $pdo, int $cooldownSeconds = 900): bool
{
    $stmt = $pdo->query("SELECT created_at FROM control_command WHERE esp_message NOT LIKE 'AUTO_FAILSAFE:%' ORDER BY id_command DESC LIMIT 1");
    $last = $stmt->fetchColumn();
    if (!$last) return false;
    return (time() - strtotime($last)) < $cooldownSeconds;
}

function createAutoFailSafeCommands(PDO $pdo, string $status): array
{
    if (!isAutoModeEnabled($pdo)) {
        return ['created' => false, 'message' => 'Mode otomatis OFF. Sistem hanya memberi notifikasi dan rekomendasi.'];
    }

    $actions = getAutoActionByStatus($status);
    if (empty($actions)) {
        return ['created' => false, 'message' => 'Status tidak membutuhkan aksi otomatis.'];
    }

    if (!isEspOnline($pdo)) {
        return ['created' => false, 'message' => 'Alat offline, pengaman otomatis ditunda sampai ESP32 online.'];
    }

    if (hasActiveCommand($pdo)) {
        return ['created' => false, 'message' => 'Masih ada perintah yang diproses alat, pengaman otomatis ditunda.'];
    }

    if (wasManualActionRecentlyExecuted($pdo, 900)) {
        return ['created' => false, 'message' => 'Tombol manual baru digunakan, pengaman otomatis ditunda 15 menit.'];
    }

    if (wasAutoActionRecentlyExecuted($pdo, 900)) {
        return ['created' => false, 'message' => 'Pengaman otomatis masih menunggu jeda 15 menit.'];
    }

    $created = [];
    foreach ($actions as $action) {
        $device = $action['device'];
        $duration = (int)$action['duration'];
        if ($device === 'kipas') $duration = min($duration, 300);
        if ($device === 'pengaduk') $duration = min($duration, 30);

        $stmt = $pdo->prepare("INSERT INTO control_command (device, command, duration, status, esp_message) VALUES (?, 'ON', ?, 'pending', ?)");
        $stmt->execute([$device, $duration, 'AUTO_FAILSAFE: ' . $status]);
        $created[] = [
            'id_command' => (int)$pdo->lastInsertId(),
            'device' => $device,
            'duration' => $duration,
        ];
    }

    return ['created' => true, 'commands' => $created, 'message' => 'Pengaman otomatis berhasil mengirim perintah ke alat.'];
}


function getTelegramConditionExplanation(string $status): string
{
    $map = [
        'Sensor Error' => 'Pembacaan data sensor berada di luar rentang valid. Perlu pemeriksaan fisik probe sebelum aktuator dijalankan.',
        'Bahaya Suhu Tinggi dan Kering' => 'Suhu kritis (>65°C) saat media kering (<40%) berisiko memicu kematian bakteri pengurai (thermal death) dan pembakaran media.',
        'Bahaya Suhu Tinggi dan Basah' => 'Suhu tinggi (>65°C) bercampur kelembaban berlebih (>65%) menutup rongga udara dan memicu fermentasi anaerobik berbau busuk.',
        'Bahaya Suhu Tinggi' => 'Suhu mencapai batas maksimal (>65°C) akibat respirasi mikroba yang sangat intensif, perlu pembuangan panas agar tetap terkendali.',
        'Panas dan Kering' => 'Fase termofilik aktif (55–64°C) namun cadangan air menipis (<40%), butuh penambahan cairan agar dekomposisi tidak melambat.',
        'Panas dan Basah' => 'Suhu termofilik tinggi (55–64°C) namun kelembaban terlalu tinggi (>65%), butuh bahan kering penyerap untuk menjaga porositas udara.',
        'Sangat Basah' => 'Media terendam air (≥75%), pori-pori oksigen tersumbat total sehingga bakteri aerobik terancam mati dan timbul bau busuk.',
        'Sangat Kering' => 'Media terlalu kering (<35%), bakteri pengurai kehilangan lapisan air untuk mencerna nutrisi sehingga pengomposan terhenti (dorman).',
        'Kering' => 'Kelembaban mulai turun (35–39%), penambahan sedikit air atau bahan segar diperlukan agar suhu tidak anjlok.',
        'Terlalu Basah' => 'Kelembaban melampaui batas ideal (65–74%), penambahan bahan kering dan aerasi diperlukan untuk mencegah kondisi becek.',
        'Suhu Tinggi Terkendali' => 'Suhu termofilik stabil (55–64°C) dengan kelembaban prima (40–65%), ideal untuk pasteurisasi alami bibit gulma dan patogen.',
        'Proses Aktif Normal' => 'Suhu (35–54°C) dan kelembaban (40–65%) berada pada kondisi mesofilik ideal untuk perombakan sampah organik rumah tangga.',
        'Suhu Rendah / Stabil' => 'Suhu stabil di rentang lingkungan (<35°C), normal di fase adaptasi awal atau fase pendinginan/pematangan akhir.',
        'Normal' => 'Kondisi kompos berada pada rentang parameter yang aman dan stabil.',
    ];

    return $map[$status] ?? 'Kondisi kompos terpantau berubah dan memerlukan pengamatan berkala.';
}

function getTelegramActionSteps(string $status, string $recommendation): array
{
    $map = [
        'Sensor Error' => [
            'Tindakan Fisik Pengguna: Periksa probe sensor suhu (DS18B20) dan kelembaban di dalam drum, pastikan tertancap kokoh dan kabel tidak terbelit pisau.',
            'Kontrol Alat: Seluruh perintah pengaduk dan kipas dinonaktifkan otomatis demi keamanan komponen elektronika.',
            'Edukasi: Pastikan konektor sensor kering dan terpasang sempurna sebelum menyalakan daya komposter kembali.',
        ],
        'Bahaya Suhu Tinggi dan Kering' => [
            'Tindakan Fisik Pengguna: Siramkan air bersih 150–250 ml secara merata menggunakan botol semprot (spray), jangan menyiram langsung dengan gayung.',
            'Kontrol Alat: Kipas aerasi dimatikan agar kelembaban tidak menguap; pengaduk dinyalakan singkat (20–30 detik) untuk meratakan air.',
            'Edukasi: Suhu >65°C tanpa air mematikan mikroorganisme aerobik dan dapat membuat media gosong/arang tanpa terurai.',
        ],
        'Bahaya Suhu Tinggi dan Basah' => [
            'Tindakan Fisik Pengguna: Tambahkan 2–3 genggam bahan kering/cokelat (sekam padi, serbuk gergaji kayu sengon, atau daun kering cacah).',
            'Kontrol Alat: Kipas aerasi dinyalakan (5 menit) untuk membuang uap panas jenuh, dan pengaduk dinyalakan (30 detik).',
            'Edukasi: Kelebihan air saat panas memicu fermentasi anaerobik yang menghasilkan gas berbau busuk tajam (amonia dan H2S).',
        ],
        'Bahaya Suhu Tinggi' => [
            'Tindakan Fisik Pengguna: Tunda penambahan sampah dapur baru selama 1–2 hari agar aktivitas populasi mikroba menstabilkan diri.',
            'Kontrol Alat: Kipas aerasi dinyalakan (5 menit) dan pengaduk aktif (30 detik) untuk memecah kantong panas di inti komposter.',
            'Edukasi: Sirkulasi udara diperlukan untuk mendinginkan komposter ke rentang kerja termofilik yang aman (55–60°C).',
        ],
        'Panas dan Kering' => [
            'Tindakan Fisik Pengguna: Percikkan air bersih atau bioaktivator (1 tutup botol EM4 + air) sekitar 100–150 ml secara merata ke permukaan kompos.',
            'Kontrol Alat: Kipas aerasi tetap OFF agar air tidak cepat habis menguap; jalankan pengadukan (20 detik) untuk meratakan kelembaban.',
            'Edukasi: Menjaga kelembaban di atas 40% mencegah suhu anjlok dini sebelum penguraian selulosa tuntas.',
        ],
        'Panas dan Basah' => [
            'Tindakan Fisik Pengguna: Taburkan 1–2 genggam bahan kering (sekam atau daun kering halus) untuk menyerap lendir air pada media.',
            'Kontrol Alat: Aktifkan kipas aerasi (5 menit) dan pengaduk (30 detik) untuk memasok oksigen segar.',
            'Edukasi: Bahan kering berfungsi membuka pori-pori udara yang tertutup air agar bakteri termofilik tetap bernapas.',
        ],
        'Sangat Basah' => [
            'Tindakan Fisik Pengguna: Segera masukkan bahan kering berpori (sekam, serbuk gergaji, atau cacahan kardus cokelat). Buka keran pembuangan cairan lindi jika ada genangan.',
            'Kontrol Alat: Kipas aerasi aktif (5 menit) dan pengaduk aktif (30 detik) secara berkala untuk mendorong evaporasi.',
            'Edukasi: Kadar air ≥75% mengundang bakteri pembusuk anaerobik yang berbau busuk dan berpotensi memicu belatung.',
        ],
        'Sangat Kering' => [
            'Tindakan Fisik Pengguna: Siramkan air bersih atau air cucian beras pertama 200–300 ml, atau campurkan sampah hijau segar (kulit buah/sayur) yang dicacah kecil.',
            'Kontrol Alat: Kipas aerasi OFF; nyalakan pengaduk (20 detik) agar kelembaban terserap ke seluruh partikel kering.',
            'Edukasi: Di bawah 35%, mikroba berhenti beraktivitas (dorman) karena ketiadaan lapisan air pelarut nutrisi.',
        ],
        'Kering' => [
            'Tindakan Fisik Pengguna: Percikkan air secukupnya (50–100 ml) atau campurkan sedikit sisa sayuran basah segar.',
            'Kontrol Alat: Kipas aerasi OFF; lakukan pengadukan ringan (15 detik).',
            'Edukasi: Uji kepal: media yang ideal terasa seperti spons basah yang baru diperas (lembab saat digenggam, namun tidak meneteskan air).',
        ],
        'Terlalu Basah' => [
            'Tindakan Fisik Pengguna: Tambahkan 1 genggam sekam padi atau daun kering remas. Tunda memasukkan sampah berair tinggi (semangka/kuah) selama 1 hari.',
            'Kontrol Alat: Kipas aerasi aktif (3 menit) dan pengaduk aktif (20 detik).',
            'Edukasi: Mengatur kelembaban ke rentang emas (50–60%) menjaga sirkulasi oksigen dan mencegah media menggumpal padat.',
        ],
        'Suhu Tinggi Terkendali' => [
            'Tindakan Fisik Pengguna: Kondisi prima! Pertahankan komposter tertutup rapat. Tidak perlu menambah air maupun bahan kering.',
            'Kontrol Alat: Kipas aerasi aktif preventif (60 detik) untuk membuang akumulasi gas panas, pengaduk OFF.',
            'Edukasi: Suhu 55–60°C adalah fase sanitasi alami yang mematikan bibit gulma, telur serangga, dan patogen berbahaya.',
        ],
        'Proses Aktif Normal' => [
            'Tindakan Fisik Pengguna: Penguraian berjalan sangat baik. Lakukan pengadukan berkala 1–2 hari sekali dan pastikan tidak ada bahan anorganik (plastik/logam) yang masuk.',
            'Kontrol Alat: Kipas dan pengaduk OFF (biarkan mikroorganisme bekerja alami tanpa gangguan).',
            'Edukasi: Ini adalah fase mesofilik aktif di mana mikroba aerob merombak karbohidrat dan protein menjadi humus subur.',
        ],
        'Suhu Rendah / Stabil' => [
            'Tindakan Fisik Pengguna: Jika baru mulai (<4 hari), tambahkan sampah hijau kaya nitrogen (sayuran segar/ampas kopi) dan bioaktivator EM4. Jika sudah lama (>14–21 hari), kondisi ini normal tanda kompos mulai matang.',
            'Kontrol Alat: Kipas dan pengaduk OFF.',
            'Edukasi: Suhu mencerminkan laju respirasi mikroba; penurunan alami di akhir siklus menandakan penguraian telah tuntas.',
        ],
    ];

    if (isset($map[$status])) {
        return $map[$status];
    }

    return [$recommendation, 'Lanjutkan monitoring suhu dan kelembaban secara berkala.'];
}

function buildTelegramSensorMessage(array $evaluation, array $averageForStatus, float $latestTemperature, float $latestMoisture): string
{
    $status = (string)($evaluation['status'] ?? 'Tidak diketahui');
    $level = strtoupper((string)($evaluation['level'] ?? 'info'));
    $recommendation = (string)($evaluation['recommendation'] ?? '-');
    $stability = $evaluation['stability'] ?? [];
    $readCount = (int)($averageForStatus['jumlah_data'] ?? 0);
    $timeText = formatDateTimeReadable(date('Y-m-d H:i:s')) . ' WITA';
    $titleIcon = in_array(strtolower((string)($evaluation['level'] ?? '')), ['bahaya', 'waspada'], true) ? '[PERINGATAN]' : '[NORMAL]';

    $steps = getTelegramActionSteps($status, $recommendation);
    $stepLines = [];
    foreach ($steps as $index => $step) {
        $stepLines[] = ($index + 1) . '. ' . $step;
    }

    $stabilityLines = '';
    if (!empty($stability['debounce_active']) && !empty($stability['candidate_status'])) {
        $stabilityLines = "\n\n<b>Catatan pembacaan</b>\n" .
            'Status baru yang terdeteksi: ' . $stability['candidate_status'] . "\n" .
            'Sistem menunggu pembacaan konsisten ' . ($stability['candidate_count'] ?? 0) . '/' . ($stability['required_consistent_reads'] ?? 3) . ' agar notifikasi tidak mudah berubah.';
    } elseif (!empty($stability['hysteresis_active']) && !empty($stability['raw_status'])) {
        $stabilityLines = "\n\n<b>Catatan pembacaan</b>\n" .
            'Sensor sempat membaca: ' . $stability['raw_status'] . "\n" .
            'Status lama masih dipertahankan sementara agar tidak bolak-balik di dekat batas.';
    }

    return $titleIcon . " <b>Smart Komposter - Peringatan Kondisi</b>\n" .
        "\n<b>Kondisi saat ini</b>\n" .
        'Status: <b>' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . "</b>\n" .
        'Tingkat: ' . htmlspecialchars($level, ENT_QUOTES, 'UTF-8') . "\n" .
        'Arti kondisi: ' . htmlspecialchars(getTelegramConditionExplanation($status), ENT_QUOTES, 'UTF-8') . "\n" .
        "\n<b>Data sensor</b>\n" .
        'Dasar status: rata-rata ' . $readCount . " pembacaan terakhir\n" .
        'Rata-rata suhu: <b>' . htmlspecialchars((string)($averageForStatus['suhu'] ?? '-'), ENT_QUOTES, 'UTF-8') . "°C</b>\n" .
        'Rata-rata kelembaban: <b>' . htmlspecialchars((string)($averageForStatus['kelembaban'] ?? '-'), ENT_QUOTES, 'UTF-8') . "%</b>\n" .
        'Suhu terbaru: ' . htmlspecialchars((string)$latestTemperature, ENT_QUOTES, 'UTF-8') . "°C\n" .
        'Kelembaban terbaru: ' . htmlspecialchars((string)$latestMoisture, ENT_QUOTES, 'UTF-8') . "%\n" .
        "\n<b>Yang perlu dilakukan</b>\n" .
        htmlspecialchars(implode("\n", $stepLines), ENT_QUOTES, 'UTF-8') .
        "\n\n<b>Rekomendasi sistem</b>\n" . htmlspecialchars($recommendation, ENT_QUOTES, 'UTF-8') .
        $stabilityLines .
        "\n\nWaktu: " . htmlspecialchars($timeText, ENT_QUOTES, 'UTF-8');
}

function buildTelegramMaturityMessage(array $maturityStatus, int $ageDays, array $avgSensor): string
{
    $status = (string)($maturityStatus['status'] ?? 'Tidak diketahui');
    $message = (string)($maturityStatus['message'] ?? '-');
    $timeText = formatDateTimeReadable(date('Y-m-d H:i:s')) . ' WITA';

    return "[UJI KEMATANGAN] <b>Smart Komposter</b>\n" .
        "\n<b>Kesimpulan sementara</b>\n" .
        'Status: <b>' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . "</b>\n" .
        'Umur proses: ' . $ageDays . " hari\n" .
        'Rata-rata suhu: ' . htmlspecialchars((string)($avgSensor['suhu'] ?? '-'), ENT_QUOTES, 'UTF-8') . "°C\n" .
        'Rata-rata kelembaban: ' . htmlspecialchars((string)($avgSensor['kelembaban'] ?? '-'), ENT_QUOTES, 'UTF-8') . "%\n" .
        "\n<b>Arahan</b>\n" . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . "\n" .
        "\n<b>Langkah pengguna</b>\n" .
        "1. Cek warna, bau, tekstur, suhu, dan lendir kompos.\n" .
        "2. Jika semua tanda fisik terpenuhi, buka dashboard lalu tekan Verifikasi Kematangan Kompos.\n" .
        "3. Jika belum terpenuhi, lanjutkan monitoring beberapa hari lagi.\n" .
        "\nWaktu: " . htmlspecialchars($timeText, ENT_QUOTES, 'UTF-8');
}

function sendTelegramNotification(string $message): bool
{
    if (TELEGRAM_BOT_TOKEN === 'ISI_TOKEN_BOT_TELEGRAM' || TELEGRAM_CHAT_ID === 'ISI_CHAT_ID_TELEGRAM') {
        return false;
    }

    $url = 'https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendMessage';
    $payload = http_build_query([
        'chat_id' => TELEGRAM_CHAT_ID,
        'text' => $message,
        'parse_mode' => 'HTML',
    ]);

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $payload,
            'timeout' => 3, // Timeout ketat 3 detik agar tidak memblokir siklus loop kontrol ESP32
        ],
    ]);

    $result = @file_get_contents($url, false, $context);
    return $result !== false;
}

function shouldSendNotification(PDO $pdo, string $status, string $jenis = 'sensor'): bool
{
    $stmt = $pdo->prepare('SELECT status_kondisi, created_at FROM notification_log WHERE jenis = ? ORDER BY id_notif DESC LIMIT 1');
    $stmt->execute([$jenis]);
    $last = $stmt->fetch();

    if (!$last) return true;
    if ($last['status_kondisi'] !== $status) return true;

    $lastTime = strtotime($last['created_at']);
    // Interval 3 hari (259.200 detik) untuk pengingat kematangan; 30 menit (1.800 detik) untuk status sensor yang sama
    $cooldown = ($jenis === 'kematangan') ? 259200 : 1800;
    return (time() - $lastTime) >= $cooldown;
}


function formatDurationShort(int $seconds): string
{
    $seconds = max(0, $seconds);
    if ($seconds < 60) return $seconds . ' detik';
    $minutes = intdiv($seconds, 60);
    if ($minutes < 60) return $minutes . ' menit';
    $hours = intdiv($minutes, 60);
    if ($hours < 24) return $hours . ' jam';
    $days = intdiv($hours, 24);
    return $days . ' hari';
}

function formatDateReadable(?string $date): string
{
    if (!$date) return '-';
    try {
        $dt = new DateTime($date, new DateTimeZone('Asia/Makassar'));
    } catch (Throwable $e) {
        return (string)$date;
    }

    $months = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
    ];
    return $dt->format('j') . ' ' . ($months[(int)$dt->format('n')] ?? $dt->format('M')) . ' ' . $dt->format('Y');
}

function formatDateTimeReadable(?string $dateTime): string
{
    if (!$dateTime) return '-';
    try {
        $date = new DateTime($dateTime);
    } catch (Throwable $e) {
        return (string)$dateTime;
    }

    $months = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
    ];
    $day = $date->format('j');
    $month = $months[(int)$date->format('n')] ?? $date->format('M');
    return $day . ' ' . $month . ' ' . $date->format('Y, H:i');
}

function formatCommandStatusLabel(?string $status): string
{
    $labels = [
        'pending' => 'Menunggu alat',
        'running' => 'Sedang berjalan',
        'done' => 'Selesai',
        'failed' => 'Dibatalkan / gagal',
    ];
    return $labels[$status ?? ''] ?? ucfirst((string)$status);
}

function formatStageStatusLabel(?string $status): string
{
    $labels = [
        'belum' => 'Belum Dimulai',
        'sedang' => 'Sedang dikerjakan',
        'selesai' => 'Selesai',
        'dilewati' => 'Dilewati dulu',
    ];
    return $labels[$status ?? ''] ?? ucfirst((string)$status);
}

function formatDeviceLabel(?string $device): string
{
    if ($device === 'kipas') return 'Kipas aerasi';
    if ($device === 'pengaduk') return 'Pengaduk kompos';
    return ucfirst((string)$device);
}

function formatEspMessageForUser(?string $message): string
{
    if (!$message) return 'Tidak ada catatan';
    if (stripos($message, 'TIMEOUT:') === 0) return 'Alat terlalu lama merespons. Periksa listrik/jaringan sebelum mencoba lagi.';
    if (stripos($message, 'STOP_REQUESTED:') === 0) return 'Tombol OFF sudah ditekan, alat sedang diminta berhenti.';
    if (stripos($message, 'MANUAL:') === 0) return 'Perintah manual sudah dikirim ke alat.';
    if (stripos($message, 'AUTO_FAILSAFE:') === 0) return 'Pengaman otomatis menjalankan alat karena kondisi kompos perlu dibantu.';
    if (stripos($message, 'Dibatalkan user') !== false) return 'Dibatalkan sebelum alat mulai bergerak.';
    return $message;
}


function syncDefaultCompostStages(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS process_stages (
        id_stage INT AUTO_INCREMENT PRIMARY KEY,
        urutan INT NOT NULL,
        nama_tahap VARCHAR(100) NOT NULL,
        deskripsi TEXT NOT NULL,
        edukasi TEXT NOT NULL,
        is_optional TINYINT(1) DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_stage_progress (
        id_progress INT AUTO_INCREMENT PRIMARY KEY,
        id_stage INT NOT NULL,
        status ENUM('belum','sedang','selesai','dilewati') DEFAULT 'belum',
        note TEXT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_stage_progress (id_stage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Pastikan tidak ada duplikasi data dan index UNIQUE aktif
    try {
        $pdo->exec("CREATE TEMPORARY TABLE IF NOT EXISTS temp_stage_cleanup AS
                    SELECT MAX(id_progress) AS max_id FROM user_stage_progress GROUP BY id_stage");
        $pdo->exec("DELETE FROM user_stage_progress WHERE id_progress NOT IN (SELECT max_id FROM temp_stage_cleanup)");
        $pdo->exec("DROP TEMPORARY TABLE IF EXISTS temp_stage_cleanup");
        $pdo->exec("ALTER TABLE user_stage_progress ADD UNIQUE KEY uniq_stage_progress (id_stage)");
    } catch (Throwable $e) {}

    // Data 8 tahapan terstruktur disesuaikan dengan arsitektur alat fisik terintegrasi 2 ruang:
    // Ruang 1 (Atas) = Mesin pencacah dengan pisau pencacah (cacahan jatuh otomatis ke Ruang 2)
    // Ruang 2 (Bawah) = Ruang pengomposan dengan pintu akrilik transparan, sensor DS18B20 & kelembaban, kipas relay, dan tuas pengaduk motor DC
    $stages = [
        [
            1, 1,
            'Pemilahan Bahan & Rasio C/N',
            'Pilah sampah hijau (sayur/kulit buah) dan sampah cokelat (daun kering/sekam) rasio 2:1. Bersihkan dari logam dan plastik.',
            'Rasio ideal C/N 25:1–30:1 (2 bagian hijau : 1 bagian cokelat) mencegah bau amonia busuk. Pastikan bebas benda keras (batu, tulang keras, logam) agar pisau pencacah Ruang 1 atas tidak rusak atau macet.',
            0,
            'belum',
            null
        ],
        [
            2, 2,
            'Pencacahan di Ruang 1 (Atas)',
            'Masukkan bahan ke corong Ruang 1 atas, nyalakan mesin pencacah. Cacahan 1–3 cm jatuh otomatis ke Ruang 2 bawah.',
            'Pencacahan memperkecil ukuran partikel menjadi 1–3 cm sehingga luas kontak mikroba berlipat ganda. Hasil cacahan langsung turun ke Ruang 2 bawah secara gravitasi tanpa perlu dipindahkan manual.',
            0,
            'belum',
            null
        ],
        [
            3, 3,
            'Inisiasi Ruang 2 & Bioaktivator',
            'Buka pintu akrilik Ruang 2, semprotkan bioaktivator (EM4) merata, putar tuas motor DC sebentar, uji kepal (50–60%), lalu kunci pintu akrilik.',
            'Buka pintu akrilik Ruang 2, semprotkan larutan EM4 + air non-kaporit secara merata. Nyalakan motor pengaduk via web 10–20 detik agar rata. Lakukan uji kepal (lembab seperti spons diperas tanpa air menetes). Kunci kembali pintu akrilik.',
            0,
            'belum',
            null
        ],
        [
            4, 4,
            'Dekomposisi Aktif Termofilik',
            'Mikroba aerobik aktif menaikkan suhu ke 45°C–60°C. Pantau grafik dan amati media dari balik pintu akrilik transparan.',
            'Fase termofilik (45°C–60°C) membuktikan mikroba bekerja mengurai bahan dan mematikan patogen. Pantau kenaikan suhu dari grafik dashboard dan pantau perubahan visual dari balik pintu akrilik tanpa perlu membuka pintu. Jika suhu > 65°C, kipas exhaust otomatis aktif.',
            0,
            'belum',
            null
        ],
        [
            5, 5,
            'Pemeliharaan via Pengaduk & Kipas',
            'Pengadukan berkala via tuas motor DC (2–3 hari sekali, 20–30 detik) dan aerasi kipas exhaust fan untuk menjaga pasokan oksigen.',
            'Mikroba aerobik membutuhkan oksigen segar di inti tumpukan. Tekan tombol kontrol motor pengaduk 20–30 detik untuk membalik media, dan biarkan kipas aerasi membuang kelembaban berlebih atau gas CO2 jenuh.',
            0,
            'belum',
            null
        ],
        [
            6, 6,
            'Stabilisasi & Pendinginan (Curing)',
            'Suhu melandai mendekati suhu ruang (28°C–32°C). Media menghitam dan remah. Dilarang mencacah sampah baru dari Ruang 1.',
            'Aktivitas bakteri termofilik mereda, beralih ke aktinomisetes yang membentuk humus stabil. Jangan memasukkan sampah basah baru ke Ruang 1 atas agar masa pematangan tidak terganggu. Amati warna media menggelap dari pintu akrilik.',
            0,
            'belum',
            null
        ],
        [
            7, 7,
            'Uji & Checklist Kematangan (Hari ≥ 21)',
            'Buka pintu akrilik Ruang 2, ambil sampel kompos, dan verifikasi 6 parameter fisik (warna, bau tanah, gembur, suhu stabil, hancur, tidak berlendir).',
            'Setelah hari ke-21 dan suhu stabil dingin, buka pintu akrilik Ruang 2 dan ambil segenggam sampel. Isi checklist 6 parameter fisik di web. Skor 6/6 memastikan kompos telah matang sempurna sesuai SNI 19-7030-2004.',
            0,
            'belum',
            null
        ],
        [
            8, 8,
            'Pemanenan via Pintu Akrilik',
            'Buka pintu akrilik Ruang 2, keluarkan kompos dengan sekop, ayak mesh 3–5 mm, dan sisakan serat kasar di Ruang 2 sebagai starter.',
            'Buka pintu akrilik berengsel Ruang 2, keluarkan pupuk kompos dengan sekop kecil. Ayak dengan saringan kawat 3–5 mm untuk memisahkan butiran halus siap pakai dari serat kasar. Masukkan kembali serat kasar ke Ruang 2 sebagai starter siklus berikutnya.',
            0,
            'belum',
            null
        ],
    ];

    $stageStmt = $pdo->prepare('INSERT INTO process_stages (id_stage, urutan, nama_tahap, deskripsi, edukasi, is_optional) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE urutan = VALUES(urutan), nama_tahap = VALUES(nama_tahap), deskripsi = VALUES(deskripsi), edukasi = VALUES(edukasi), is_optional = VALUES(is_optional)');
    $progressStmt = $pdo->prepare("INSERT INTO user_stage_progress (id_stage, status, note) SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM user_stage_progress WHERE id_stage = ?)");

    foreach ($stages as $stage) {
        [$id, $order, $name, $description, $education, $optional, $defaultStatus, $defaultNote] = $stage;
        $stageStmt->execute([$id, $order, $name, $description, $education, $optional]);
        $progressStmt->execute([$id, $defaultStatus, $defaultNote, $id]);
    }

    // Pastikan selalu ada tepat 1 tahap yang sedang berstatus 'sedang' (aktif)
    // HANYA JIKA ada proses pengomposan yang berstatus 'aktif' di database.
    // Jika proses belum dimulai, semua tahap tetap berstatus 'belum' (siaga).
    $activeProcess = getActiveCompostProcess($pdo);
    if ($activeProcess) {
        $activeCount = (int)$pdo->query("SELECT COUNT(*) FROM user_stage_progress WHERE status = 'sedang'")->fetchColumn();
        if ($activeCount === 0) {
            $firstBelum = $pdo->query("SELECT id_stage FROM user_stage_progress WHERE status = 'belum' ORDER BY id_stage ASC LIMIT 1")->fetchColumn();
            if ($firstBelum) {
                setStageProgress($pdo, (int)$firstBelum, 'sedang');
            } else {
                setStageProgress($pdo, 1, 'sedang');
            }
        }
    }
}

function getStageImagePath(int $order): ?string
{
    $dir = __DIR__ . '/../assets/img/stages';
    if (!is_dir($dir)) {
        return null;
    }

    $candidates = [
        "Stage {$order}.jpg",
        "Stage {$order}.jpeg",
        "Stage {$order}.png",
        "Stage {$order}.webp",
        "stage-{$order}.jpg",
        "stage-{$order}.png",
        "tahap-{$order}.jpg",
        "tahap-{$order}.png",
    ];

    foreach ($candidates as $candidate) {
        if (file_exists("{$dir}/{$candidate}")) {
            return "assets/img/stages/{$candidate}";
        }
    }

    $files = scandir($dir);
    if ($files !== false) {
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (preg_match('/(?:stage|tahap)\s*[-_]?\s*' . $order . '\b/i', $file)) {
                return "assets/img/stages/{$file}";
            }
        }
    }

    return null;
}

function getMaturityImagePath(int $index): ?string
{
    $dir = __DIR__ . '/../assets/img/kematangan';
    if (!is_dir($dir)) {
        return null;
    }

    $files = scandir($dir);
    if ($files !== false) {
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (preg_match('/^' . $index . '[\.\s_-]/i', $file)) {
                return "assets/img/kematangan/{$file}";
            }
        }
    }

    return null;
}

function getDeviceImagePath(): ?string
{
    $candidates = [
        'assets/img/Gambar Alat.jpg',
        'assets/img/Gambar Alat.png',
        'assets/img/Gambar Alat.jpeg',
        'assets/img/Gambar Alat.webp',
        'assets/img/alat.jpg',
        'assets/img/alat.png',
    ];

    foreach ($candidates as $cand) {
        if (file_exists(__DIR__ . '/../' . $cand)) {
            return $cand;
        }
    }

    return null;
}

function getWifiRemoteConfig(PDO $pdo): array
{
    ensureApplicationSettingsSchema($pdo);
    $action    = getSetting($pdo, 'wifi_pending_action', 'none');
    $ssid      = getSetting($pdo, 'wifi_target_ssid', '');
    $password  = getSetting($pdo, 'wifi_target_password', '');
    $updatedAt = getSetting($pdo, 'wifi_updated_at', '');
    $lastRes   = getSetting($pdo, 'wifi_last_result', '');

    // Kadaluarsa otomatis setelah 15 menit (900 detik) agar perintah lama tidak menyalakan restart mendadak
    if (in_array($action, ['switch', 'reset'], true) && $updatedAt !== '') {
        $ts = strtotime($updatedAt);
        if ($ts !== false && (time() - $ts) > 900) {
            setSetting($pdo, 'wifi_pending_action', 'none');
            setSetting($pdo, 'wifi_target_password', '');
            setSetting($pdo, 'wifi_last_result', 'Permintaan pengaturan Wi-Fi kedaluwarsa setelah 15 menit.');
            $action   = 'none';
            $password = '';
            $lastRes  = 'Permintaan pengaturan Wi-Fi kedaluwarsa setelah 15 menit.';
        }
    }

    return [
        'action'      => $action,
        'ssid'        => $ssid,
        'password'    => $password,
        'updated_at'  => $updatedAt,
        'last_result' => $lastRes,
    ];
}

function queueWifiRemoteConfig(PDO $pdo, string $action, string $ssid = '', string $password = ''): void
{
    ensureApplicationSettingsSchema($pdo);
    $nowText = date('Y-m-d H:i:s');
    setSetting($pdo, 'wifi_pending_action', $action);
    setSetting($pdo, 'wifi_target_ssid', $ssid);
    setSetting($pdo, 'wifi_target_password', $password);
    setSetting($pdo, 'wifi_updated_at', $nowText);
    $label = $action === 'reset'
        ? 'Menunggu ESP32 mereset Wi-Fi ke mode hotspot setup...'
        : 'Menunggu ESP32 mengambil kredensial Wi-Fi baru (' . $ssid . ')...';
    setSetting($pdo, 'wifi_last_result', $label);
}

function acknowledgeWifiRemoteConfig(PDO $pdo, string $statusMsg): void
{
    ensureApplicationSettingsSchema($pdo);
    setSetting($pdo, 'wifi_pending_action', 'none');
    setSetting($pdo, 'wifi_target_password', '');
    setSetting($pdo, 'wifi_updated_at', date('Y-m-d H:i:s'));
    setSetting($pdo, 'wifi_last_result', substr($statusMsg, 0, 250));
}

function jsonResponse(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
?>
