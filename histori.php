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
initializeApplicationSchema($pdo);

try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $e) {}

$sensorView = $_GET['sensor_view'] ?? 'latest';
$allowedSensorViews = ['latest', 'date'];
if (!in_array($sensorView, $allowedSensorViews, true)) {
    $sensorView = 'latest';
}

$todayWita  = (new DateTime('now', new DateTimeZone('Asia/Makassar')))->format('Y-m-d');
$sensorDate = $_GET['sensor_date'] ?? $todayWita;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sensorDate)) {
    $sensorDate = $todayWita;
} else {
    // Batasi tanggal wajar: tidak melebihi hari ini dan tidak lebih dari 1 tahun ke belakang
    $minDate = (new DateTime('now', new DateTimeZone('Asia/Makassar')))->modify('-1 year')->format('Y-m-d');
    if ($sensorDate > $todayWita || $sensorDate < $minDate) {
        $sensorDate = $todayWita;
    }
}

$sensorTotal  = (int) $pdo->query('SELECT COUNT(*) FROM sensor_data')->fetchColumn();
$sensorRows   = [];
$selectedDateCount = null;

if ($sensorView === 'date') {
    $startDate = $sensorDate . ' 00:00:00';
    $endDate   = (new DateTime($sensorDate, new DateTimeZone('Asia/Makassar')))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM sensor_data WHERE created_at >= ? AND created_at < ?');
    $countStmt->execute([$startDate, $endDate]);
    $selectedDateCount = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT * FROM sensor_data WHERE created_at >= ? AND created_at < ? ORDER BY id_data DESC LIMIT 500');
    $stmt->execute([$startDate, $endDate]);
    $sensorRows = $stmt->fetchAll();
    $sensorTitleLabel = 'Tanggal ' . formatDateReadable($sensorDate) . ' (' . $selectedDateCount . ' data)';
} else {
    $stmt = $pdo->query('SELECT * FROM sensor_data ORDER BY id_data DESC LIMIT 100');
    $sensorRows = $stmt->fetchAll();
    $sensorTitleLabel = '100 data terbaru dari ' . $sensorTotal . ' data';
}

// notification_log diakses dengan try-catch karena dibuat secara lazy (mungkin belum ada pada install baru)
try {
    $notifRows = $pdo->query('SELECT * FROM notification_log ORDER BY id_notif DESC LIMIT 100')->fetchAll();
} catch (Throwable $e) {
    $notifRows = [];
}

$commandRows = $pdo->query('SELECT * FROM control_command ORDER BY id_command DESC LIMIT 100')->fetchAll();
$stageRows   = $pdo->query('SELECT s.urutan, s.nama_tahap, p.status, p.note, p.updated_at FROM process_stages s LEFT JOIN user_stage_progress p ON s.id_stage = p.id_stage ORDER BY s.urutan ASC')->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Histori Data - Smart Komposter</title>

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
            <a class="nav-item active" href="histori.php">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                <span>Histori Data</span>
            </a>
            <a class="nav-item nav-wifi-desktop" href="wifi.php">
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
                <a href="wifi.php" class="mobile-wifi-btn" title="Pengaturan Wi-Fi Alat">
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
                <p class="eyebrow">Histori Data Telemetri</p>
                <h1>Histori Data Sensor &amp; Aktivitas Komposter</h1>
                <p class="muted">Audit lengkap pembacaan suhu, kelembaban, riwayat kontrol aktuator, dan log aktivitas sistem.</p>
            </div>
        </header>

        <section class="card table-card">
            <div class="section-title history-section-title">
                <div>
                    <h2>Histori Suhu dan Kelembaban Media</h2>
                    <p class="muted">Untuk performa optimal pemuatan data, pembacaan riwayat dapat difilter berdasarkan tanggal. Pilih satu tanggal untuk melihat data sensor selama 1 hari penuh.</p>
                </div>
                <form method="get" class="history-filter-form">
                    <label for="sensor_view">Tampilkan</label>
                    <select id="sensor_view" name="sensor_view" onchange="this.form.submit()">
                        <option value="latest" <?= $sensorView === 'latest' ? 'selected' : '' ?>>100 data terbaru</option>
                        <option value="date" <?= $sensorView === 'date' ? 'selected' : '' ?>>Berdasarkan tanggal</option>
                    </select>
                    <input type="date" id="sensor_date" name="sensor_date" value="<?= htmlspecialchars($sensorDate) ?>" aria-label="Pilih tanggal riwayat sensor" <?= $sensorView === 'date' ? '' : 'disabled' ?>>
                    <button class="btn small" type="submit">Terapkan</button>
                    <span><?= htmlspecialchars($sensorTitleLabel) ?></span>
                </form>
            </div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Waktu</th><th>Suhu</th><th>Kelembaban</th><th>Sumber Data</th><th>Kondisi</th><th>Saran Tindakan</th></tr></thead>
                    <tbody>
                    <?php if (empty($sensorRows)): ?>
                        <tr>
                            <td colspan="6" class="empty-row">Belum ada data sensor pada pilihan ini.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($sensorRows as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars(formatDateTimeReadable($row['created_at'])) ?></td>
                                <td><?= htmlspecialchars($row['suhu']) ?>°C</td>
                                <td><?= htmlspecialchars($row['kelembaban']) ?>%</td>
                                <td><?= ($row['data_source'] ?? 'legacy_history') === 'sensor_device' ? 'Sensor ESP32' : 'Histori Lama' ?></td>
                                <td><?= htmlspecialchars($row['status_kondisi']) ?></td>
                                <td><?= htmlspecialchars($row['rekomendasi']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card table-card">
            <div class="section-title"><h2>Riwayat Tahapan Kompos</h2></div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>No</th><th>Tahap</th><th>Kondisi</th><th>Catatan</th><th>Terakhir Diubah</th></tr></thead>
                    <tbody>
                    <?php foreach ($stageRows as $row): ?>
                        <tr>
                            <td><?= htmlspecialchars($row['urutan']) ?></td>
                            <td><?= htmlspecialchars($row['nama_tahap']) ?></td>
                            <td><span class="status-pill status-<?= htmlspecialchars($row['status'] ?? 'belum') ?>"><?= htmlspecialchars(formatStageStatusLabel($row['status'])) ?></span></td>
                            <td><?= htmlspecialchars($row['note'] ?? '-') ?></td>
                            <td><?= ($row['status'] === 'belum' || empty($row['updated_at'])) ? '-' : htmlspecialchars(formatDateTimeReadable($row['updated_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card table-card">
            <div class="section-title"><h2>Riwayat Kontrol Alat</h2></div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Waktu</th><th>Alat</th><th>Tombol</th><th>Durasi</th><th>Kondisi</th></tr></thead>
                    <tbody>
                    <?php foreach ($commandRows as $row): ?>
                        <tr>
                            <td><?= htmlspecialchars(formatDateTimeReadable($row['created_at'])) ?></td>
                            <td><?= htmlspecialchars(formatDeviceLabel($row['device'])) ?></td>
                            <td><?= htmlspecialchars($row['command']) ?></td>
                            <td><?= htmlspecialchars($row['duration']) ?> detik</td>
                            <td><span class="status-pill status-<?= htmlspecialchars($row['status']) ?>"><?= htmlspecialchars(formatCommandStatusLabel($row['status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card table-card">
            <div class="section-title"><h2>Riwayat Peringatan</h2></div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Waktu</th><th>Jenis</th><th>Kondisi Kompos</th><th>Pesan</th><th>Notifikasi Telegram</th></tr></thead>
                    <tbody>
                    <?php foreach ($notifRows as $row): ?>
                        <tr>
                            <td><?= htmlspecialchars(formatDateTimeReadable($row['created_at'])) ?></td>
                            <td><?= htmlspecialchars($row['jenis']) ?></td>
                            <td><?= htmlspecialchars($row['status_kondisi']) ?></td>
                            <td><?= htmlspecialchars($row['pesan']) ?></td>
                            <td><?= $row['telegram_sent'] ? 'Terkirim' : 'Tidak/Belum terkirim' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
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
