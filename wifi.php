<?php
require_once __DIR__ . '/includes/csrf.php';
startSecureSession();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Security headers
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' http://192.168.4.1;");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/csrf.php';
initializeApplicationSchema($pdo);

try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}

$espConnection = getEspConnectionState($pdo);
$isEspOnline   = !empty($espConnection['is_online']);
$wifiRemote    = getWifiRemoteConfig($pdo);
$hasPending    = in_array($wifiRemote['action'], ['switch', 'reset'], true);
$csrfToken     = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Koneksi Wi-Fi Alat - Smart Komposter</title>

    <!-- PWA (Progressive Web App) Support -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#059669">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Smart Komposter">
    <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">

    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>
    <aside class="sidebar">
        <div class="brand-box">
            <div class="brand-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/>
                </svg>
            </div>
            <div class="brand-text">
                <h2>Smart Komposter</h2>
                <span>Sistem Tertutup IoT</span>
            </div>
        </div>
        <nav class="nav-menu">
            <a class="nav-item" href="index.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>Monitoring &amp; Kontrol</span>
            </a>
            <a class="nav-item" href="tahapan.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <span>8 Tahap Kompos</span>
            </a>
            <a class="nav-item" href="kematangan.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <span>Uji Kematangan</span>
            </a>
            <a class="nav-item" href="histori.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>Histori Data</span>
            </a>
            <a class="nav-item active nav-wifi-desktop" href="wifi.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                <span>Koneksi Wi-Fi</span>
            </a>
            <a class="nav-item" href="ganti_password.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <span>Ganti Sandi</span>
            </a>
            <a class="nav-item nav-logout" href="logout.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                <span>Keluar Akun</span>
            </a>
        </nav>
    </aside>

    <main class="main-content">
        <!-- Header Bar Khusus Tampilan Ponsel (Mobile Header) -->
        <div class="mobile-header-bar">
            <div class="mobile-brand">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>
                <span>Smart Komposter</span>
            </div>
            <div class="mobile-header-actions">
                <a href="wifi.php" class="mobile-wifi-btn active" title="Pengaturan Wi-Fi Alat">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                    <span>Wi-Fi</span>
                </a>
                <a href="logout.php" class="mobile-logout-btn" title="Keluar Akun">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Keluar</span>
                </a>
            </div>
        </div>

        <header class="topbar">
            <div>
                <span class="eyebrow">Pengaturan Jaringan Perangkat IoT</span>
                <h1>Koneksi Wi-Fi Smart Komposter</h1>
                <p class="muted section-subtitle">Kelola koneksi Wi-Fi ESP32: lakukan konfigurasi awal melalui hotspot alat, atau pindahkan jaringan Wi-Fi secara jarak jauh saat alat online.</p>
            </div>
            <div class="last-update">
                <span class="last-update-title">Status Koneksi ESP32</span>
                <strong>
                    <span id="espConnectionBadge" class="badge <?= htmlspecialchars($espConnection['class']) ?>" data-esp-online="<?= $isEspOnline ? '1' : '0' ?>">
                        <?= htmlspecialchars($espConnection['label']) ?>
                    </span>
                </strong>
                <small id="wifiLastSeenText" class="connection-age">
                    <?= !empty($espConnection['last_seen']) ? 'Terakhir terhubung: ' . htmlspecialchars(formatDateTimeReadable($espConnection['last_seen'])) . ' WITA' : 'Alat belum pernah terhubung ke server' ?>
                </small>
            </div>
        </header>

        <!-- Ringkasan Info Wi-Fi Perangkat Saat Ini -->
        <section class="card wifi-current-section">
            <div class="section-title">
                <div>
                    <h2>Informasi Jaringan Perangkat Saat Ini</h2>
                    <p class="muted section-subtitle">Data Wi-Fi terakhir yang dilaporkan oleh mikrokontroler ESP32.</p>
                </div>
                <span id="wifiOnlineStatusPill" class="badge <?= $isEspOnline ? 'success' : 'secondary' ?>"><?= $isEspOnline ? 'Siap Ganti Wi-Fi Jarak Jauh' : 'Mode Koneksi Awal / Langsung' ?></span>
            </div>

            <div class="wifi-status-grid">
                <div class="wifi-info-tile">
                    <span class="tile-label">Nama Wi-Fi (SSID)</span>
                    <strong id="wifiCurrentSsid"><?= !empty($espConnection['wifi_ssid']) ? htmlspecialchars($espConnection['wifi_ssid']) : 'Belum Terhubung' ?></strong>
                </div>
                <div class="wifi-info-tile">
                    <span class="tile-label">Alamat IP Lokal Alat</span>
                    <strong id="wifiCurrentLocalIp"><?= !empty($espConnection['local_ip']) ? htmlspecialchars($espConnection['local_ip']) : '-' ?></strong>
                </div>
                <div class="wifi-info-tile">
                    <span class="tile-label">Hotspot Darurat Alat</span>
                    <strong>SmartKomposter-Setup</strong>
                    <small>Pass: <code>komposter123</code></small>
                </div>
                <div class="wifi-info-tile">
                    <span class="tile-label">Status Sinkronisasi Web</span>
                    <strong id="wifiSyncStatus"><?= !empty($wifiRemote['last_result']) ? htmlspecialchars($wifiRemote['last_result']) : 'Normal / Tidak ada antrean' ?></strong>
                </div>
            </div>
        </section>

        <!-- Grid 2 Panel: Form Terpadu Satu Halaman & Ringkasan Alur Koneksi -->
        <div class="wifi-page-grid">
            <!-- Panel Kiri: Pengaturan Terpadu (Koneksi Awal & Ganti Wi-Fi) -->
            <section class="card">
                <div class="section-title">
                    <div>
                        <h2>Atur Koneksi Wi-Fi Alat</h2>
                        <p class="muted section-subtitle">Satu formulir yang sama untuk menghubungkan alat baru pertama kali ataupun memindahkan alat yang sudah online ke Wi-Fi lain.</p>
                    </div>
                </div>

                <div id="wifiModeBanner" class="wifi-mode-banner <?= $isEspOnline ? 'is-online' : 'is-offline' ?>">
                    <div>
                        <strong id="wifiModeBannerTitle" class="wifi-banner-title">
                            <?= $isEspOnline ? 'Mode Alat Online: Siap Ganti Wi-Fi Tanpa Kabel' : 'Mode Koneksi Awal / Alat Offline: Tetap Atur Langsung di Halaman Ini' ?>
                        </strong>
                        <p id="wifiModeBannerDesc" class="wifi-banner-desc">
                            <?= $isEspOnline
                                ? 'Isi nama &amp; kata sandi Wi-Fi baru di bawah untuk memindahkan ESP32 ke router atau hotspot lain secara jarak jauh.'
                                : 'Sambungkan Wi-Fi HP/laptop ke hotspot <strong>SmartKomposter-Setup</strong> (sandi: <code>komposter123</code>) atau colok kabel USB ESP32, lalu scan, isi, dan simpan langsung dari form ini.' ?>
                        </p>
                    </div>
                </div>

                <form id="wifiUnifiedForm" class="wifi-form-stack">
                    <div class="form-field">
                        <label for="newWifiSsid">Nama Wi-Fi (SSID 2.4GHz)</label>
                        <div class="ssid-input-group">
                            <input type="text" id="newWifiSsid" name="ssid" maxlength="32" placeholder="Contoh: WiFi_Rumah_2.4G" required>
                            <button type="button" class="btn secondary" id="wifiScanHotspotBtn">Scan Wi-Fi Alat</button>
                        </div>
                        <div class="wifi-scan-select-wrap" id="wifiScanSelectWrap" style="display: none;">
                            <select id="wifiScannedSelect" aria-label="Pilih jaringan Wi-Fi hasil scan ESP32">
                                <option value="">-- Pilih jaringan Wi-Fi terdeteksi --</option>
                            </select>
                        </div>
                        <small class="field-hint">Wajib jaringan <strong>2.4GHz</strong>. Klik <em>Scan Wi-Fi Alat</em> saat terhubung ke hotspot ESP32 untuk mendeteksi jaringan di sekitar alat, atau ketik nama Wi-Fi secara manual.</small>
                    </div>

                    <div class="form-field">
                        <label for="wifiPasswordInput">Password Wi-Fi</label>
                        <div class="password-input-row">
                            <input type="password" id="wifiPasswordInput" name="password" maxlength="64" placeholder="Kosongkan jika Wi-Fi terbuka tanpa password">
                            <button type="button" class="btn small secondary" id="toggleWifiPassword">Lihat</button>
                        </div>
                    </div>

                    <div class="wifi-action-row">
                        <button type="submit" class="btn primary" id="wifiSwitchSubmitBtn">
                            <?= $isEspOnline ? 'Simpan &amp; Ganti Wi-Fi Alat (Jarak Jauh)' : 'Simpan &amp; Sambungkan Wi-Fi Alat (Lewat Hotspot)' ?>
                        </button>
                        <button type="button" class="btn danger" id="wifiResetPortalBtn" data-requires-esp="1" style="<?= $isEspOnline ? '' : 'display: none;' ?>">
                            Reset Wi-Fi &amp; Buka Hotspot Setup
                        </button>
                    </div>

                    <div class="wifi-method-divider">
                        <span>Atau Pilih Jalur Pengiriman Langsung</span>
                    </div>

                    <div class="wifi-alt-actions">
                        <button type="button" class="btn secondary" id="wifiDirectApBtn">Kirim via Hotspot (192.168.4.1)</button>
                        <button type="button" class="btn secondary" id="wifiUsbSerialBtn">Kirim via Kabel USB (Serial)</button>
                    </div>

                    <?php if ($hasPending): ?>
                        <div class="wifi-pending-box" id="wifiPendingBox">
                            <span>Sedang menunggu ESP32 mengambil perintah (<strong><?= htmlspecialchars($wifiRemote['action'] === 'reset' ? 'Buka Hotspot Setup' : 'Pindah ke: ' . $wifiRemote['ssid']) ?></strong>).</span>
                            <button type="button" class="btn small secondary" id="wifiCancelPendingBtn">Batalkan</button>
                        </div>
                    <?php endif; ?>

                    <div id="wifiConfigMessage" class="mini-message"></div>
                </form>
            </section>

            <!-- Panel Kanan: Ringkasan Alur Cepat (Tetap di Satu Halaman) -->
            <section class="card">
                <div class="section-title">
                    <div>
                        <h2>Alur Koneksi Cepat (Tanpa Keluar Halaman)</h2>
                        <p class="muted section-subtitle">Panduan ringkas menyambungkan ESP32 baru maupun mengganti jaringan Wi-Fi langsung dari dashboard ini.</p>
                    </div>
                </div>

                <ol class="wifi-steps-list">
                    <li>
                        <span class="wifi-step-title">1. Koneksi Awal Tanpa Kabel (Alat Baru / Offline)</span>
                        <p>Nyalakan komposter (tunggu ±15 detik hingga hotspot <code>SmartKomposter-Setup</code> aktif dengan kata sandi <code>komposter123</code>). Sambungkan Wi-Fi ponsel atau laptop ke hotspot alat tersebut sambil tetap berada di halaman ini.</p>
                    </li>
                    <li>
                        <span class="wifi-step-title">2. Scan atau Masukkan Nama Wi-Fi</span>
                        <p>Gunakan tombol <strong>Scan Wi-Fi Alat</strong> untuk mendeteksi sinyal Wi-Fi 2.4GHz di sekitar komposter (atau masukkan nama Wi-Fi dan kata sandi secara manual), lalu klik tombol hijau <strong>Simpan &amp; Sambungkan</strong>.</p>
                    </li>
                    <li>
                        <span class="wifi-step-title">3. Alternatif Kabel USB Serial (Laptop/PC)</span>
                        <p>Jika mengakses dashboard melalui laptop dengan kabel data USB yang tercolok ke ESP32, Anda dapat mengirim konfigurasi secara langsung menggunakan opsi <strong>Kirim via Kabel USB (Serial)</strong> pada peramban Chrome atau Edge.</p>
                    </li>
                    <li>
                        <span class="wifi-step-title">4. Pindah Jaringan Saat Alat Sudah Online</span>
                        <p>Setelah perangkat terhubung dan berstatus <strong>Alat Online</strong>, Anda dapat memindahkan ESP32 ke jaringan router atau hotspot baru kapan saja melalui formulir di samping tanpa perlu menekan tombol fisik atau memasang kabel ulang.</p>
                    </li>
                </ol>

                <div class="wifi-tip-card">
                    <strong>Catatan Jaringan &amp; Perangkat:</strong>
                    <p>Gunakan selalu jaringan Wi-Fi <strong>2.4GHz</strong> (ESP32 tidak mendukung Wi-Fi 5GHz). Setelah Wi-Fi tersimpan, ESP32 restart otomatis dan berstatus <strong>Alat Online</strong> dalam ±15 detik.</p>
                </div>
            </section>
        </div>
    </main>

    <script>
        window.csrfToken = <?= json_encode($csrfToken) ?>;
    </script>
    <script src="assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/assets/js/dashboard.js') ?>"></script>
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function() {
                navigator.serviceWorker.register('sw.js').catch(function(err) {
                    console.log('PWA ServiceWorker error:', err);
                });
            });
        }
    </script>
</body>
</html>
