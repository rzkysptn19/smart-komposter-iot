<?php
// includes/config.php
// Konfigurasi global aplikasi Smart Komposter.
// Mendukung konfigurasi langsung di file ini maupun environment variable (Docker / .env).
// Lihat .env.example untuk panduan pengisian.

// Konfigurasi bot Telegram.
// Token bot Telegram dari @BotFather.
if (!defined('TELEGRAM_BOT_TOKEN')) {
    define('TELEGRAM_BOT_TOKEN', getenv('TELEGRAM_BOT_TOKEN') ?: 'ISI_TOKEN_BOT_TELEGRAM');
}

// Chat ID tujuan notifikasi (pengguna atau grup).
if (!defined('TELEGRAM_CHAT_ID')) {
    define('TELEGRAM_CHAT_ID', getenv('TELEGRAM_CHAT_ID') ?: 'ISI_CHAT_ID_TELEGRAM');
}

// Token perangkat ESP32 untuk autentikasi request dari mikrokontroler.
// Harus sama persis dengan DEVICE_TOKEN pada kode ESP32.ino.
if (!defined('SMART_COMPOSTER_DEVICE_TOKEN')) {
    $devToken = getenv('SMART_COMPOSTER_DEVICE_TOKEN');
    if (empty($devToken) || $devToken === 'ISI_TOKEN_PERANGKAT_ESP32') {
        if (getenv('APP_ENV') === 'production') {
            throw new RuntimeException('FATAL SECURITY: SMART_COMPOSTER_DEVICE_TOKEN wajib dikonfigurasi di file .env untuk lingkungan produksi.');
        }
        // Pada lingkungan non-produksi/development, gunakan token acak kriptografis berentropi tinggi
        $devToken = 'DEV_' . bin2hex(random_bytes(16));
    }
    define('SMART_COMPOSTER_DEVICE_TOKEN', $devToken);
}

// Pengaturan batas waktu kematangan kompos.
// Hari minimum sebelum pengecekan kematangan pertama kali dikirim (21 hari).
if (!defined('MATURITY_EARLY_CHECK_DAYS')) {
    define('MATURITY_EARLY_CHECK_DAYS', (int)(getenv('MATURITY_EARLY_CHECK_DAYS') ?: 21));
}

// Hari minimum proses agar kompos dapat diverifikasi matang melalui checklist fisik 6 parameter (21 hari).
if (!defined('MATURITY_READY_MIN_DAYS')) {
    define('MATURITY_READY_MIN_DAYS', (int)(getenv('MATURITY_READY_MIN_DAYS') ?: 21));
}

// Interval pengingat pengecekan ulang jika checklist belum mencapai 6/6 (3 hari).
if (!defined('MATURITY_RECHECK_INTERVAL_DAYS')) {
    define('MATURITY_RECHECK_INTERVAL_DAYS', (int)(getenv('MATURITY_RECHECK_INTERVAL_DAYS') ?: 3));
}
