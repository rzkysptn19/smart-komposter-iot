-- ============================================================
-- Smart Komposter — Skema Database
-- ============================================================
-- File ini hanya berisi struktur tabel dan data contoh minimal.
-- Gunakan file ini untuk setup database di server baru.
--
-- Database  : smartkomposter
-- Charset   : utf8mb4
-- Collation : utf8mb4_unicode_ci
-- ============================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+08:00";


-- ============================================================
-- Tabel: users
-- Akun pengguna untuk login ke dashboard.
-- ============================================================
CREATE TABLE IF NOT EXISTS `users` (
  `id_user`    INT AUTO_INCREMENT PRIMARY KEY,
  `username`   VARCHAR(80)  NOT NULL UNIQUE,
  `password`   VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PERINGATAN KEAMANAN KRITIS: Segera ubah kata sandi default ("admin123") melalui halaman ganti_password.php setelah instalasi!
INSERT INTO `users` (`username`, `password`) VALUES
('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');


-- ============================================================
-- Tabel: sensor_data
-- Riwayat pembacaan suhu dan kelembaban dari ESP32.
-- ============================================================
CREATE TABLE IF NOT EXISTS `sensor_data` (
  `id_data`        INT AUTO_INCREMENT PRIMARY KEY,
  `suhu`           DECIMAL(5,2)  NOT NULL,
  `kelembaban`     DECIMAL(5,2)  NOT NULL,
  `data_source`    VARCHAR(30)   NOT NULL DEFAULT 'legacy_history',
  `status_kondisi` VARCHAR(80)   NULL,
  `rekomendasi`    TEXT          NULL,
  `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sensor_source_created` (`data_source`, `created_at`, `id_data`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: control_command
-- Perintah ON/OFF yang dikirim dashboard ke ESP32.
-- ============================================================
CREATE TABLE IF NOT EXISTS `control_command` (
  `id_command`        INT AUTO_INCREMENT PRIMARY KEY,
  `device`            VARCHAR(30)   NOT NULL,
  `command`           VARCHAR(10)   NOT NULL DEFAULT 'ON',
  `duration`          INT           NOT NULL DEFAULT 0,
  `status`            ENUM('pending','running','done','failed') DEFAULT 'pending',
  `created_at`        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `started_at`        TIMESTAMP NULL,
  `finished_at`       TIMESTAMP NULL,
  `stopped_at`        TIMESTAMP NULL,
  `executed_at`       TIMESTAMP NULL,
  `runtime_seconds`   INT           NOT NULL DEFAULT 0,
  `esp_message`       VARCHAR(255)  NULL,
  `stop_requested`    TINYINT(1)    NOT NULL DEFAULT 0,
  `stop_requested_at` TIMESTAMP NULL,
  INDEX `idx_control_status_device` (`status`, `device`),
  INDEX `idx_control_created`       (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: app_settings
-- Pengaturan aplikasi (mode otomatis, kalibrasi sensor, dll).
-- ============================================================
CREATE TABLE IF NOT EXISTS `app_settings` (
  `setting_key`   VARCHAR(80)  PRIMARY KEY,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES
('auto_mode',                        'off'),
('moisture_dry_adc',                 '370'),
('moisture_ideal_adc',               '460'),
('moisture_wet_adc',                 '630'),
('moisture_current_adc',             '0'),
('moisture_current_percent',         '0'),
('moisture_current_adc_updated_at',  '-');


-- ============================================================
-- Tabel: device_status
-- Status koneksi dan informasi perangkat ESP32.
-- ============================================================
CREATE TABLE IF NOT EXISTS `device_status` (
  `id_device`   TINYINT     PRIMARY KEY,
  `device_name` VARCHAR(80) NOT NULL DEFAULT 'ESP32 Smart Komposter',
  `last_seen`   DATETIME    NOT NULL,
  `ip_address`  VARCHAR(45) NULL,
  `local_ip`    VARCHAR(45) NULL,
  `wifi_ssid`   VARCHAR(120) NULL,
  `firmware`    VARCHAR(80) NULL,
  `message`     VARCHAR(255) NULL,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: compost_status_state
-- Status stabil kompos untuk hysteresis & debounce pembacaan sensor.
-- ============================================================
CREATE TABLE IF NOT EXISTS `compost_status_state` (
  `id_state`              TINYINT     PRIMARY KEY,
  `stable_status`         VARCHAR(80) NULL,
  `candidate_status`      VARCHAR(80) NULL,
  `candidate_count`       INT         NOT NULL DEFAULT 0,
  `candidate_first_seen`  DATETIME    NULL,
  `last_temperature_avg`  DECIMAL(6,2) NULL,
  `last_moisture_avg`     DECIMAL(6,2) NULL,
  `updated_at`            TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `compost_status_state` (`id_state`, `stable_status`, `candidate_status`, `candidate_count`)
VALUES (1, NULL, NULL, 0);


-- ============================================================
-- Tabel: process_stages
-- Definisi tahapan proses pengomposan (master data).
-- ============================================================
CREATE TABLE IF NOT EXISTS `process_stages` (
  `id_stage`    INT AUTO_INCREMENT PRIMARY KEY,
  `urutan`      INT          NOT NULL,
  `nama_tahap`  VARCHAR(100) NOT NULL,
  `deskripsi`   TEXT         NOT NULL,
  `edukasi`     TEXT         NOT NULL,
  `is_optional` TINYINT(1)   DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `process_stages` (`id_stage`, `urutan`, `nama_tahap`, `deskripsi`, `edukasi`, `is_optional`) VALUES
(1, 1, 'Pemilahan Sampah Organik', 'Pilah sampah dapur bernutrisi dan pisahkan dari bahan non-organik atau berbahaya.',                          'Pilih sampah hijau (sayur, buah, sisa makanan) dan sampah cokelat (daun kering, serbuk kayu, sekam). Jangan masukkan plastik, kaca, logam, daging berlemak tebal, atau bahan kimia.', 0),
(2, 2, 'Pencacahan Bahan',        'Potong atau cacah bahan organik menjadi ukuran kecil (2–5 cm) sebelum dimasukkan.',                         'Ukuran partikel kecil memperluas area kontak bagi mikroorganisme pembusuk dan mencegah pisau pengaduk komposter tersangkut saat motor berputar.', 0),
(3, 3, 'Pemasukan & Aktivator',   'Masukkan bahan ke dalam komposter tertutup dan tambahkan bioaktivator (EM4 / molase).',                     'Siramkan aktivator secukupnya hingga media terasa lembap seperti spons yang diperas (kelembaban ideal ~50-60%). Jangan sampai tergenang air, lalu tutup rapat komposter.', 0),
(4, 4, 'Dekomposisi Aktif',       'Fase dekomposisi aktif di mana mikroba berkembang pesat dan suhu kompos meningkat.',                         'Suhu di dalam komposter akan naik hingga 45°C–60°C (fase termofilik). Kenaikan suhu membuktikan mikroba bekerja mengurai bahan dan mematikan patogen. Pantau grafik suhu pada dashboard.', 0),
(5, 5, 'Pemeliharaan Rutin & Aerasi', 'Lakukan pengadukan rutin dan nyalakan aerasi kipas untuk menjaga pasokan oksigen mikroba.',             'Komposter tertutup memerlukan aerasi dan pembalikan media secara berkala (2–3 hari sekali). Anda dapat melakukan aksi pengadukan manual berulang kali selama fase pemeliharaan ini.', 0),
(6, 6, 'Stabilisasi & Pematangan', 'Suhu komposter berangsur turun mendekati suhu lingkungan dan tekstur kompos mulai matang.',                 'Aktivitas mikroba mulai melambat, bahan berubah warna menjadi cokelat kehitaman dan bau menyengat hilang berganti aroma tanah. Jangan menambah bahan basah baru pada fase ini.', 0),
(7, 7, 'Uji & Checklist Kematangan', 'Verifikasi kualitas fisik kematangan kompos melalui checklist 6 tanda fisik di dashboard.',               'Kompos yang siap panen harus memenuhi 6 tanda: warna gelap, aroma tanah segar, tekstur gembur/remah, suhu tidak panas, bahan awal hancur, dan tidak berlendir/berminyak.', 0),
(8, 8, 'Pemanenan & Pengayakan',  'Panen kompos dari komposter tertutup dan ayak untuk memisahkan serat kasar.',                               'Kompos halus hasil ayakan siap dicampurkan ke tanaman sebagai pupuk organik berkualitas tinggi. Sisa serat kasar dapat digunakan kembali sebagai starter untuk siklus kompos berikutnya.', 0);


-- ============================================================
-- Tabel: user_stage_progress
-- Progres tahapan proses pengomposan yang sedang berjalan.
-- ============================================================
CREATE TABLE IF NOT EXISTS `user_stage_progress` (
  `id_progress` INT AUTO_INCREMENT PRIMARY KEY,
  `id_stage`    INT  NOT NULL,
  `status`      ENUM('belum','sedang','selesai','dilewati') DEFAULT 'belum',
  `note`        TEXT NULL,
  `updated_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_stage_progress` (`id_stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inisialisasi awal: seluruh tahapan berstatus belum (siap dimulai)
INSERT INTO `user_stage_progress` (`id_stage`, `status`, `note`) VALUES
(1, 'belum', NULL),
(2, 'belum', NULL),
(3, 'belum', NULL),
(4, 'belum', NULL),
(5, 'belum', NULL),
(6, 'belum', NULL),
(7, 'belum', NULL),
(8, 'belum', NULL);


-- ============================================================
-- Tabel: compost_process
-- Riwayat sesi proses pengomposan (mulai & selesai).
-- ============================================================
CREATE TABLE IF NOT EXISTS `compost_process` (
  `id_process`      INT AUTO_INCREMENT PRIMARY KEY,
  `started_at`      DATETIME     NOT NULL,
  `completed_at`    DATETIME     NULL,
  `status`          ENUM('aktif','selesai') DEFAULT 'aktif',
  `maturity_status` VARCHAR(80)  NOT NULL DEFAULT 'berjalan',
  `next_check_at`   DATETIME     NULL,
  `note`            TEXT         NULL,
  `completed_note`  TEXT         NULL,
  `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_compost_status_started` (`status`, `started_at`),
  INDEX `idx_compost_next_check`     (`status`, `next_check_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: maturity_checks
-- Hasil checklist fisik kematangan kompos dari pengguna.
-- ============================================================
CREATE TABLE IF NOT EXISTS `maturity_checks` (
  `id_check`             INT AUTO_INCREMENT PRIMARY KEY,
  `id_process`           INT          NULL,
  `warna_gelap`          TINYINT(1)   DEFAULT 0,
  `bau_tanah`            TINYINT(1)   DEFAULT 0,
  `tekstur_gembur`       TINYINT(1)   DEFAULT 0,
  `suhu_tidak_panas`     TINYINT(1)   DEFAULT 0,
  `bahan_sulit_dikenali` TINYINT(1)   DEFAULT 0,
  `tidak_berlendir`      TINYINT(1)   DEFAULT 0,
  `score`                INT          DEFAULT 0,
  `hasil`                VARCHAR(80)  NOT NULL,
  `catatan`              TEXT         NULL,
  `created_at`           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_process_created` (`id_process`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: notification_log
-- Riwayat notifikasi yang dikirim ke Telegram.
-- ============================================================
CREATE TABLE IF NOT EXISTS `notification_log` (
  `id_notif`       INT AUTO_INCREMENT PRIMARY KEY,
  `jenis`          VARCHAR(30)  NOT NULL,
  `status_kondisi` VARCHAR(80)  NOT NULL,
  `pesan`          TEXT         NULL,
  `telegram_sent`  TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Tabel: moisture_calibration
-- Kalibrasi sensor kelembaban kapasitif (ADC 12-bit).
-- ============================================================
CREATE TABLE IF NOT EXISTS `moisture_calibration` (
  `id_calibration` INT AUTO_INCREMENT PRIMARY KEY,
  `dry_adc`        INT          NOT NULL DEFAULT 370,
  `ideal_adc`      INT          NOT NULL DEFAULT 460,
  `wet_adc`        INT          NOT NULL DEFAULT 630,
  `label`          VARCHAR(80)  NOT NULL DEFAULT 'Kalibrasi Default',
  `created_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `moisture_calibration` (`dry_adc`, `ideal_adc`, `wet_adc`, `label`) VALUES
(370, 460, 630, 'Kalibrasi Default — sesuaikan dengan sensor Anda');
